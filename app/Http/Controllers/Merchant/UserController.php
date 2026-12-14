<?php

namespace App\Http\Controllers\Merchant;

use App\Http\Controllers\Controller;
use App\MerchantBranchUser;
use App\Partners;
use App\Support\MerchantStaffRoles;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $merchant = $this->ownedMerchant();
        $branches = $merchant->locations()->orderBy('address_1')->orderBy('city')->get();
        $role = $request->string('role')->toString();
        $status = $request->string('status')->toString();
        $search = trim($request->string('search')->toString());

        $assignments = MerchantBranchUser::query()
            ->with(['user.roles', 'branch'])
            ->where('partner_id', $merchant->id);

        if ($request->filled('branch_id')) {
            $assignments->where('partner_location_id', $request->integer('branch_id'));
        }

        if (array_key_exists($role, MerchantStaffRoles::LABELS)) {
            $assignments->whereHas('user.roles', fn ($query) => $query->where('name', $role));
        }

        if (in_array($status, ['active', 'disabled'], true)) {
            $assignments->where('active', $status === 'active');
        }

        if ($search !== '') {
            $assignments->whereHas('user', function ($query) use ($search) {
                $query->where(function ($userQuery) use ($search) {
                    $userQuery->where('firstname', 'like', "%{$search}%")
                        ->orWhere('lastname', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('mobile', 'like', "%{$search}%");
                });
            });
        }

        $allAssignments = MerchantBranchUser::query()->where('partner_id', $merchant->id);

        return view('merchant.pages.users.index', [
            'branches' => $branches,
            'merchantUsers' => $assignments
                ->orderByDesc('active')
                ->latest('id')
                ->paginate(25)
                ->withQueryString(),
            'userStats' => [
                'total' => (clone $allAssignments)->count(),
                'active' => (clone $allAssignments)->where('active', true)->count(),
                'disabled' => (clone $allAssignments)->where('active', false)->count(),
                'branches' => (clone $allAssignments)->where('active', true)->distinct()->count('partner_location_id'),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $merchant = $this->ownedMerchant();
        $validated = $request->validate([
            'role' => ['required', Rule::in(array_keys(MerchantStaffRoles::LABELS))],
            'firstname' => ['required', 'string', 'max:100'],
            'lastname' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')],
            'mobile' => ['required', 'string', 'max:30'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'partner_location_id' => [
                'required',
                'integer',
                Rule::exists('partner_location', 'id')->where('partner_id', $merchant->id),
            ],
        ]);

        DB::transaction(function () use ($validated, $merchant) {
            $attributes = [
                'firstname' => $validated['firstname'],
                'lastname' => $validated['lastname'],
                'email' => $validated['email'],
                'mobile' => $validated['mobile'],
                'password' => Hash::make($validated['password']),
                'api_token' => null,
            ];

            if (Schema::hasColumn('users', 'name')) {
                $attributes['name'] = trim($validated['firstname'].' '.$validated['lastname']);
            }

            if (Schema::hasColumn('users', 'must_change_password')) {
                $attributes['must_change_password'] = true;
                $attributes['temporary_password_created_at'] = now();
            }

            $user = new User;
            $user->forceFill($attributes)->save();
            $user->assignRole($validated['role']);

            MerchantBranchUser::query()->create([
                'user_id' => $user->id,
                'partner_id' => $merchant->id,
                'partner_location_id' => $validated['partner_location_id'],
                'created_by_user_id' => Auth::id(),
                'active' => true,
            ]);
        });

        return redirect()->route('merchant.dashboard.users.index')
            ->with('success', 'Branch user created successfully.');
    }

    public function update(MerchantBranchUser $merchantUser, Request $request)
    {
        $merchant = $this->ownedMerchant();
        abort_unless((int) $merchantUser->partner_id === (int) $merchant->id, 404);

        $validated = $request->validate([
            'partner_location_id' => [
                'required',
                'integer',
                Rule::exists('partner_location', 'id')->where('partner_id', $merchant->id),
            ],
            'active' => ['required', 'boolean'],
            'role' => ['nullable', Rule::in(array_keys(MerchantStaffRoles::LABELS))],
        ]);

        abort_if((int) $merchantUser->user_id === (int) $merchant->user_id, 403);

        DB::transaction(function () use ($merchantUser, $validated) {
            $accessChanged = (int) $merchantUser->partner_location_id !== (int) $validated['partner_location_id'];
            $merchantUser->update([
                'partner_location_id' => $validated['partner_location_id'],
                'active' => $validated['active'],
            ]);

            if (isset($validated['role'])) {
                $user = $merchantUser->user;
                $accessChanged = $accessChanged || ! $user->hasRole($validated['role']);
                // Only replace merchant staff roles; preserve unrelated account roles.
                foreach (['partner', ...array_keys(MerchantStaffRoles::LABELS)] as $role) {
                    if ($user->hasRole($role)) {
                        $user->removeRole($role);
                    }
                }
                $user->assignRole($validated['role']);
            }

            if (! $merchantUser->active || $accessChanged) {
                $merchantUser->user()->update(['api_token' => null]);
            }
        });

        return redirect()->route('merchant.dashboard.users.index')
            ->with('success', 'Branch user assignment updated successfully.');
    }

    private function ownedMerchant(): Partners
    {
        return Partners::query()->where('user_id', Auth::id())->firstOrFail();
    }
}

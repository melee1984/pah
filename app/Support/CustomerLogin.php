<?php

namespace App\Support;

use App\Services\CustomerOtpService;
use App\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerLogin
{
    /** Find one customer by email address or Philippine mobile number. */
    public static function find(string $identifier): ?User
    {
        $identifier = trim($identifier);
        $mobile = CustomerOtpService::normalizePhilippineMobile($identifier);

        if ($mobile) {
            $users = User::query()
                ->whereIn(
                    DB::raw("REPLACE(REPLACE(mobile, ' ', ''), '-', '')"),
                    CustomerOtpService::mobileVariants($mobile),
                )
                ->limit(2)
                ->get();

            return $users->count() === 1 ? $users->first() : null;
        }

        return User::query()
            ->whereRaw('LOWER(email) = ?', [Str::lower($identifier)])
            ->first();
    }
}

<?php

namespace App\Http\Controllers\Api\Mobile\Store;

use App\Http\Controllers\Controller;
use App\Services\StatementPayments;
use App\StatementAccount;
use App\StatementAccountItem;
use App\Support\MerchantStaffRoles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StatementAccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $statements = $this->publishedStatements($request)
            ->latest('issued_at')
            ->latest('id')
            ->get()
            ->map(fn (StatementAccount $statement) => $this->statementData($statement))
            ->values();

        return response()->json([
            'status' => 1,
            'statements' => $statements,
        ]);
    }

    public function show(string $statement, Request $request, StatementPayments $statementPayments): JsonResponse
    {
        $statement = $this->publishedStatements($request)
            ->with('items')
            ->findOrFail($statement);
        $payments = $statementPayments->forStatement($statement);
        $balances = $payments->pluck('balance_centavos');
        $confirmed = $balances->filter(fn ($balance) => $balance !== null);

        return response()->json([
            'status' => 1,
            'statement' => $this->statementData($statement) + [
                'settlement' => [
                    'merchant_owes_centavos' => $confirmed->isEmpty() ? null : $confirmed->filter(fn ($balance) => $balance > 0)->sum(),
                    'pahatud_owes_centavos' => $confirmed->isEmpty() ? null : -$confirmed->filter(fn ($balance) => $balance < 0)->sum(),
                    'pending_order_count' => $balances->count() - $confirmed->count(),
                ],
                'orders' => $statement->items->map(fn (StatementAccountItem $item) => [
                    'order_number' => $item->order_number,
                    'id' => $item->order_id,
                    'completed_at' => $item->completed_at?->toIso8601String(),
                    'fulfillment_type' => $item->fulfillment_type,
                    'order_status' => $item->order_status,
                    'quantity' => $item->quantity,
                    'subtotal_amount' => $item->subtotal_amount,
                    'convenience_fee_amount' => $item->convenience_fee_amount,
                    'vat_amount' => $item->vat_amount,
                    'delivery_fee_amount' => $item->delivery_fee_amount,
                    'discount_amount' => $item->discount_amount,
                    'total_amount' => $item->total_amount,
                    'commission_amount' => $item->commission_amount,
                    'merchant_net_amount' => $item->merchant_net_amount,
                    'payment_method_name' => $payments[$item->id]['payment_method_name'],
                    'payment_type' => $payments[$item->id]['payment_type'],
                    'funds_recipient' => $payments[$item->id]['funds_recipient'],
                ])->values(),
            ],
        ]);
    }

    private function publishedStatements(Request $request): Builder
    {
        $merchant = $request->attributes->get('merchantAccount');
        abort_unless(
            $merchant && ($request->attributes->get('merchantAccessType') === 'parent'
                || $request->user()?->hasRole(MerchantStaffRoles::APP_USER)),
            403,
            'Only merchant owners can view statements.',
        );

        return StatementAccount::query()
            ->where('partner_id', $merchant->id)
            ->whereIn('status', [
                StatementAccount::STATUS_PUBLISHED,
                StatementAccount::STATUS_ISSUED_LEGACY,
            ]);
    }

    private function statementData(StatementAccount $statement): array
    {
        return [
            'id' => $statement->id,
            'reference' => $statement->reference,
            'status' => StatementAccount::STATUS_PUBLISHED,
            'period_start' => $statement->period_start?->toIso8601String(),
            'period_end' => $statement->period_end?->toIso8601String(),
            'issued_at' => $statement->issued_at?->toIso8601String(),
            'order_count' => $statement->order_count,
            'subtotal_amount' => $statement->subtotal_amount,
            'convenience_fee_amount' => $statement->convenience_fee_amount,
            'vat_amount' => $statement->vat_amount,
            'delivery_fee_amount' => $statement->delivery_fee_amount,
            'discount_amount' => $statement->discount_amount,
            'total_amount' => $statement->total_amount,
            'commission_amount' => $statement->commission_amount,
            'merchant_net_amount' => $statement->merchant_net_amount,
            'notes' => $statement->notes,
        ];
    }
}

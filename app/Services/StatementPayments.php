<?php

namespace App\Services;

use App\Model\Orders\Orders;
use App\PaymentMethod;
use App\StatementAccount;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class StatementPayments
{
    public const MERCHANT = 'merchant';

    public const PAHATUD = 'pahatud';

    public const TYPES = [
        'cod' => 'COD',
        'online' => 'Online',
        'cash' => 'Cash at merchant',
        'unknown' => 'Other / unknown',
    ];

    public function forOrders(ModelCollection $orders): Collection
    {
        if ($orders->isEmpty()) {
            return collect();
        }

        $orders->loadMissing('cart.payment');
        if (Schema::hasTable('dining_payments')) {
            $orders->loadMissing('billRound.bill.payment.method');
        }

        $deliveryPayments = collect();
        $hasQuickPay = Schema::hasTable('quickpay_checkouts');
        if ($hasQuickPay && Schema::hasColumn('quickpay_checkouts', 'rider_delivery_id') && Schema::hasTable('rider_api_deliveries')) {
            $deliveryPayments = DB::table('quickpay_checkouts as payments')
                ->join('rider_api_deliveries as deliveries', 'deliveries.id', '=', 'payments.rider_delivery_id')
                ->leftJoin('payment_method as methods', 'methods.id', '=', 'payments.payment_method_id')
                ->whereIn('deliveries.legacy_order_id', $orders->modelKeys())
                ->where('payments.status', 'paid')
                ->orderBy('payments.id')
                ->get(['deliveries.legacy_order_id', 'payments.payment_method_id', 'payments.livemode', 'methods.title'])
                ->keyBy('legacy_order_id');
        }

        $billPaymentKeys = $orders->toBase()
            ->map(fn (Orders $order) => ($order->getRelations()['billRound'] ?? null)?->bill?->payment)
            ->filter(fn ($payment) => $payment?->method_name === 'QuickPay')
            ->pluck('idempotency_key');
        $liveBillPayments = $hasQuickPay && $billPaymentKeys->isNotEmpty()
            ? DB::table('quickpay_checkouts')->whereIn('request_key', $billPaymentKeys)
                ->whereNotNull('dining_bill_id')->where('status', 'paid')->where('livemode', true)
                ->pluck('request_key')->flip()
            : collect();

        return $orders->toBase()->mapWithKeys(fn (Orders $order) => [
            $order->id => $this->resolve($order, $deliveryPayments->get($order->id), $liveBillPayments),
        ]);
    }

    private function resolve(Orders $order, ?object $deliveryPayment, Collection $liveBillPayments): array
    {
        if ($deliveryPayment) {
            return [
                'payment_method_id' => $deliveryPayment->payment_method_id,
                'payment_method_name' => $deliveryPayment->title ?? 'QuickPay',
                'payment_type' => 'online',
                'funds_recipient' => (bool) $deliveryPayment->livemode ? self::MERCHANT : null,
            ];
        }

        $cart = $order->cart;
        $recorded = ($order->getRelations()['billRound'] ?? null)?->bill?->payment;
        $methodId = $recorded->payment_method_id ?? $cart?->payment_id;
        $method = $recorded ? $recorded->method : $cart?->payment;

        $type = match (true) {
            $recorded?->method_name === 'QuickPay' => 'online',
            $recorded?->method_name === 'Cash' => 'cash',
            (int) $methodId === PaymentMethod::CHECKOUT_COD && $cart?->requiresDelivery() => 'cod',
            $method?->isCash() ?? false => 'cash',
            $method?->isQuickPay() ?? false,
            in_array((int) $methodId, [PaymentMethod::CHECKOUT_CREDIT_CARD, PaymentMethod::CHECKOUT_GCASH], true) => 'online',
            default => 'unknown',
        };

        $recipient = $recorded && ($recorded->method_name !== 'QuickPay' || $liveBillPayments->has($recorded->idempotency_key))
            ? self::MERCHANT : null;

        return [
            'payment_method_id' => $methodId,
            'payment_method_name' => $recorded?->method_name === 'QuickPay'
                ? ($method?->title ?? 'QuickPay')
                : ($recorded?->method_name ?? $method?->title ?? ($type === 'cod' ? 'COD' : null)),
            'payment_type' => $type,
            'funds_recipient' => $recipient,
        ];
    }

    public function forStatement(StatementAccount $statement): Collection
    {
        $legacyOrderIds = $statement->items->whereNull('payment_type')->pluck('order_id');
        $legacy = $this->forOrders($legacyOrderIds->isEmpty()
            ? new ModelCollection
            : Orders::whereKey($legacyOrderIds->all())->get());

        return $statement->items->mapWithKeys(function ($item) use ($legacy) {
            $payment = $legacy->get($item->order_id, [
                'payment_method_name' => $item->payment_method_name,
                'payment_type' => $item->payment_type ?? 'unknown',
                'funds_recipient' => $item->funds_recipient,
            ]);
            $payment['balance_centavos'] = match ($payment['funds_recipient']) {
                self::MERCHANT => (int) round((float) $item->commission_amount * 100),
                self::PAHATUD => -(int) round((float) $item->merchant_net_amount * 100),
                default => null,
            };

            return [$item->id => $payment];
        });
    }
}

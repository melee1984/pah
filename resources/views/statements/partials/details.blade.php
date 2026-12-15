@php
    $paymentTypes = \App\Services\StatementPayments::TYPES;
    $commissionByType = $statement->items->groupBy(fn ($item) => $payments[$item->id]['payment_type']);
    $balances = $payments->pluck('balance_centavos');
    $merchantOwes = $balances->filter(fn ($amount) => $amount > 0)->sum();
    $pahatudOwes = -$balances->filter(fn ($amount) => $amount < 0)->sum();
    $unresolvedOrders = $statement->items->filter(fn ($item) => $payments[$item->id]['balance_centavos'] === null);
    $unresolvedCount = $unresolvedOrders->count();
    $hasConfirmedSettlement = $unresolvedCount < $statement->items->count();
    $money = fn ($centavos) => '₱'.number_format($centavos / 100, 2);
@endphp
<div class="statement-document">
    <div class="statement-document-header"><div><span class="admin-eyebrow">Statement of account</span><h2>{{ $statement->reference }}</h2><p>{{ $statement->isPublished() ? 'Published' : 'Draft generated' }} {{ ($statement->issued_at ?: $statement->created_at)->format('F d, Y · g:i A') }}</p></div><span class="dashboard-status-pill {{ $statement->isPublished() ? 'is-success' : 'is-warning' }}">{{ $statement->isPublished() ? 'Published' : 'Draft' }}</span></div>
    <div class="statement-parties"><div><small>Merchant</small><strong>{{ $statement->partner?->restaurant_name ?? 'Unavailable' }}</strong><span>{{ $statement->partner?->registered_business_name }}</span><span>{{ $statement->partner?->address }}</span></div><div><small>Statement period</small><strong>{{ $statement->period_start?->format('M d, Y') }} – {{ $statement->period_end?->format('M d, Y') }}</strong><span>{{ number_format($statement->order_count) }} completed {{ Str::plural('order', $statement->order_count) }}</span></div></div>
    <section class="statement-settlement" aria-labelledby="statement-settlement-heading">
        <h3 id="statement-settlement-heading">Settlement summary</h3>
        <div class="statement-summary-grid">
            <div class="is-net"><small>Merchant owes Pahatud</small><strong>{{ $hasConfirmedSettlement ? $money($merchantOwes) : 'Pending review' }}</strong></div>
            <div><small>Total Pahatud commission</small><strong>₱{{ number_format($statement->commission_amount, 2) }}</strong></div>
            <div><small>Pahatud owes merchant</small><strong>{{ $hasConfirmedSettlement ? $money($pahatudOwes) : 'Pending review' }}</strong></div>
        </div>
        <p>The merchant owes commission on orders where the merchant received the customer’s payment. Settlement amounts are shown before remittances or adjustments.</p>
        @if($unresolvedCount)
            <p><strong>₱{{ number_format($unresolvedOrders->sum('commission_amount'), 2) }} in commission pending settlement review.</strong>
                Confirm who received payment for {{ $unresolvedCount }} {{ Str::plural('order', $unresolvedCount) }} to include {{ $unresolvedCount === 1 ? 'it' : 'them' }} in the settlement totals.</p>
        @endif
        @if($statement->items->contains(fn ($item) => $item->payment_type === null))
            <p>For older statement lines, payment details come from the current order records.</p>
        @endif
    </section>
    <div class="table-responsive">
        <table class="table dashboard-data-table statement-detail-table">
            <thead><tr><th>Completed</th><th>Order</th><th>Type</th><th>Status</th><th>Payment method</th><th>Subtotal</th><th>Convenience</th><th>VAT</th><th>Delivery</th><th>Discount</th><th>Total</th><th>Commission</th><th>Merchant net</th></tr></thead>
            <tbody>
                @foreach($statement->items as $item)
                    @php($payment = $payments[$item->id])
                    <tr>
                        <td>{{ $item->completed_at?->format('M d, Y') }}<small>{{ $item->completed_at?->format('g:i A') }}</small></td>
                        <td><strong>#{{ $item->order_number ?? $item->order_id }}</strong></td>
                        <td>{{ str($item->fulfillment_type ?: 'delivery')->replace('_', ' ')->title() }}</td>
                        <td><span class="dashboard-status-pill is-success">{{ $item->order_status }}</span></td>
                        <td class="statement-payment-cell">
                            {{ $payment['payment_method_name'] ?? 'Unknown' }}
                            @if($payment['payment_method_name'] !== $paymentTypes[$payment['payment_type']])
                                <small>{{ $paymentTypes[$payment['payment_type']] }}</small>
                            @endif
                            <small>{{ match($payment['funds_recipient']) {
                                'merchant' => 'Received by merchant',
                                'pahatud' => 'Received by Pahatud',
                                default => 'Needs settlement review',
                            } }}</small>
                        </td>
                        <td>₱{{ number_format($item->subtotal_amount, 2) }}</td>
                        <td>₱{{ number_format($item->convenience_fee_amount, 2) }}</td>
                        <td>₱{{ number_format($item->vat_amount, 2) }}</td>
                        <td>₱{{ number_format($item->delivery_fee_amount, 2) }}</td>
                        <td>₱{{ number_format($item->discount_amount, 2) }}</td>
                        <td>₱{{ number_format($item->total_amount, 2) }}</td>
                        <td>₱{{ number_format($item->commission_amount, 2) }}</td>
                        <td><strong>₱{{ number_format($item->merchant_net_amount, 2) }}</strong></td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr><td colspan="5"><strong>Statement totals</strong></td><td>₱{{ number_format($statement->subtotal_amount, 2) }}</td><td>₱{{ number_format($statement->convenience_fee_amount, 2) }}</td><td>₱{{ number_format($statement->vat_amount, 2) }}</td><td>₱{{ number_format($statement->delivery_fee_amount, 2) }}</td><td>₱{{ number_format($statement->discount_amount, 2) }}</td><td>₱{{ number_format($statement->total_amount, 2) }}</td><td>₱{{ number_format($statement->commission_amount, 2) }}</td><td><strong>₱{{ number_format($statement->merchant_net_amount, 2) }}</strong></td></tr></tfoot>
        </table>
    </div>
    @if($statement->notes)<div class="statement-note"><strong>Note</strong><p>{{ $statement->notes }}</p></div>@endif
    <div class="statement-summary-grid"><div><small>Customer order total</small><strong>₱{{ number_format($statement->total_amount, 2) }}</strong></div><div><small>Less rider delivery fees</small><strong>− ₱{{ number_format($statement->delivery_fee_amount, 2) }}</strong></div><div><small>Less Pahatud commission</small><strong>− ₱{{ number_format($statement->commission_amount, 2) }}</strong></div><div class="is-net"><small>Merchant net amount</small><strong>₱{{ number_format($statement->merchant_net_amount, 2) }}</strong></div></div>
    <div class="statement-summary-grid" aria-label="Pahatud commission by payment type">
        @foreach(array_keys($paymentTypes) as $type)
            @if(in_array($type, ['cod', 'online'], true) || $commissionByType->has($type))
                <div><small>{{ match($type) {
                    'cod' => 'Pahatud commission on COD orders',
                    'online' => 'Pahatud commission on online orders',
                    'cash' => 'Pahatud commission on in-store cash orders',
                    default => 'Pahatud commission on other orders',
                } }}</small><strong>₱{{ number_format($commissionByType->get($type, collect())->sum('commission_amount'), 2) }}</strong></div>
            @endif
        @endforeach
    </div>
</div>

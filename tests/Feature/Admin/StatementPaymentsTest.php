<?php

namespace Tests\Feature\Admin;

use App\Model\Cart;
use App\Model\Orders\Orders;
use App\PaymentMethod;
use App\Services\StatementPayments;
use App\StatementAccount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class StatementPaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_delivery_checkout_overrides_cod_preference(): void
    {
        Schema::create('payment_method', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });
        DB::table('payment_method')->insert(['id' => 6, 'title' => 'GCash (QuickPay)']);

        $deliveryId = DB::table('rider_api_deliveries')->insertGetId([
            'reference' => Str::uuid()->toString(),
            'legacy_order_id' => 20,
            'current_state' => 'delivered',
            'merchant_name' => 'Test merchant',
        ]);
        $checkout = [
            'rider_delivery_id' => $deliveryId,
            'partner_id' => 1,
            'payment_method_id' => 6,
            'amount_cents' => 10000,
            'livemode' => true,
            'request_body' => '{}',
        ];
        DB::table('quickpay_checkouts')->insert($checkout + ['request_key' => Str::uuid()->toString(), 'status' => 'paid']);
        DB::table('quickpay_checkouts')->insert($checkout + ['request_key' => Str::uuid()->toString(), 'status' => 'expired']);

        $orders = new Collection([$this->codOrder(20), $this->codOrder(21)]);
        $payments = app(StatementPayments::class)->forOrders($orders);

        $this->assertSame('online', $payments[20]['payment_type']);
        $this->assertSame('GCash (QuickPay)', $payments[20]['payment_method_name']);
        $this->assertSame('merchant', $payments[20]['funds_recipient']);
        $this->assertSame('cod', $payments[21]['payment_type']);
        $this->assertNull($payments[21]['funds_recipient']);
    }

    public function test_statement_renders_commission_subtotals_and_both_settlement_directions(): void
    {
        $statement = StatementAccount::create([
            'reference' => 'SOA-TEST',
            'partner_id' => 1,
            'order_count' => 3,
            'commission_amount' => 40,
            'merchant_net_amount' => 245,
        ]);
        $statement->items()->createMany([
            ['order_id' => 1, 'payment_type' => 'cod', 'payment_method_name' => 'COD', 'funds_recipient' => 'pahatud', 'commission_amount' => 15, 'merchant_net_amount' => 85],
            ['order_id' => 2, 'payment_type' => 'online', 'payment_method_name' => 'GCash', 'funds_recipient' => 'merchant', 'commission_amount' => 20, 'merchant_net_amount' => 80],
            ['order_id' => 3, 'payment_type' => 'cod', 'payment_method_name' => 'COD', 'commission_amount' => 5, 'merchant_net_amount' => 80],
        ]);
        $statement->refresh()->setRelation('partner', null);
        $payments = app(StatementPayments::class)->forStatement($statement);

        $this->assertSame([-8500, 2000, null], $payments->pluck('balance_centavos')->all());

        $html = view('statements.partials.details', compact('statement', 'payments'))->render();
        $this->assertStringContainsString('Pahatud commission on COD orders</small><strong>₱20.00', $html);
        $this->assertStringContainsString('Pahatud commission on online orders</small><strong>₱20.00', $html);
        $this->assertStringContainsString('Merchant owes Pahatud</small><strong>₱20.00', $html);
        $this->assertStringContainsString('Pahatud owes merchant</small><strong>₱85.00', $html);
        $this->assertStringContainsString('₱5.00 in commission pending settlement review.', $html);
        $this->assertStringContainsString('Total Pahatud commission</small><strong>₱40.00', $html);

        $statement->items()->update(['funds_recipient' => null]);
        $statement->load('items');
        $payments = app(StatementPayments::class)->forStatement($statement);
        $html = view('statements.partials.details', compact('statement', 'payments'))->render();

        $this->assertStringContainsString('Merchant owes Pahatud</small><strong>Pending review', $html);
        $this->assertStringContainsString('₱40.00 in commission pending settlement review.', $html);
    }

    private function codOrder(int $id): Orders
    {
        $cart = new Cart(['payment_id' => PaymentMethod::CHECKOUT_COD]);
        $cart->setRelation('payment', (new PaymentMethod(['title' => 'COD']))->forceFill(['id' => PaymentMethod::CHECKOUT_COD]));

        return (new Orders)->forceFill(['id' => $id])->setRelation('cart', $cart)->setRelation('billRound', null);
    }
}

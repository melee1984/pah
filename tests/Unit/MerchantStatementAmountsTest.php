<?php

namespace Tests\Unit;

use App\Services\MerchantStatementAmounts;
use PHPUnit\Framework\TestCase;

class MerchantStatementAmountsTest extends TestCase
{
    public function test_merchant_gross_excludes_rider_delivery_fee(): void
    {
        $this->assertSame(1000.0, MerchantStatementAmounts::gross(
            total: 1050,
            deliveryFee: 50,
        ));
    }

    public function test_merchant_net_excludes_rider_delivery_fee(): void
    {
        $this->assertSame(850.0, MerchantStatementAmounts::net(
            total: 1050,
            commission: 150,
            deliveryFee: 50,
        ));
    }

    public function test_merchant_net_keeps_two_decimal_precision(): void
    {
        $this->assertSame(84.45, MerchantStatementAmounts::net(
            total: 100.01,
            commission: 10.005,
            deliveryFee: 5.56,
        ));
    }
}

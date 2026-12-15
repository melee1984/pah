<?php

namespace App\Services;

class MerchantStatementAmounts
{
    public static function net(float $total, float $commission, float $deliveryFee): float
    {
        return round($total - $commission - $deliveryFee, 2);
    }
}

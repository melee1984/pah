<?php

namespace App\Services;

class MerchantStatementAmounts
{
    public static function gross(float $total, float $deliveryFee): float
    {
        return round($total - $deliveryFee, 2);
    }

    public static function net(float $total, float $commission, float $deliveryFee): float
    {
        return round(self::gross($total, $deliveryFee) - $commission, 2);
    }
}

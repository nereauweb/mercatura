<?php

declare(strict_types=1);

namespace App\Support\Tracking;

/**
 * The one place that decides which amount the events carry: `value` and
 * `price` go through here with the goods amount excluding VAT and shipping,
 * and leave unchanged. To send amounts with VAT, change this function only.
 */
final class TrackedAmount
{
    /** @param  int  $decimals  2 for totals; unit prices keep 4, so that price × quantity adds up to the value on large quantities */
    public static function of(float $netGoods, int $decimals = 2): float
    {
        return round($netGoods, $decimals);
    }
}

<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * Pure rules of "below the minimum" and of crossing a threshold.
 *
 * A consumable's minimum is either a fixed quantity (CON_Stock_Minimo) or a percentage of its target
 * stock (CON_Minimo_Porcentaje of CON_Stock_Objetivo, rounded up so 25 % of 10 asks for 3). The
 * percentage wins when both are set. A minimum of 0 means "not watched".
 */
final class StockRules
{
    public static function effectiveMinimum(int $fixed, ?int $target, ?int $percent): int
    {
        if (null !== $target && $target > 0 && null !== $percent && $percent > 0) {
            return (int) ceil($target * $percent / 100);
        }

        return max(0, $fixed);
    }

    public static function isLow(int $stock, int $minimum): bool
    {
        return $minimum > 0 && $stock <= $minimum;
    }

    /** The alert fires only when the value goes from above the threshold to at or below it. */
    public static function crossedDown(int $before, int $after, int $threshold): bool
    {
        return $threshold > 0 && $before > $threshold && $after <= $threshold;
    }

    /** Licence seats: used reach the percentage of the total (80 % by default). */
    public static function seatsExhausted(int $used, int $total, int $percent): bool
    {
        return $total > 0 && $used * 100 >= $total * $percent;
    }

    /** Ink: what remains is at or below the alert level of its consumable. */
    public static function inkLow(int $level, ?int $alertLevel): bool
    {
        return null !== $alertLevel && $alertLevel > 0 && $level <= $alertLevel;
    }
}

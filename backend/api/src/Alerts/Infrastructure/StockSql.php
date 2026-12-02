<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

/**
 * The effective minimum of a consumable written once in SQL, for every query that asks "is it low?"
 * (attention tray, consumables list, alerts). Same rule as App\Alerts\Domain\StockRules::effectiveMinimum.
 */
final class StockSql
{
    public static function minimum(string $alias): string
    {
        return "CASE WHEN {$alias}.\"CON_Stock_Objetivo\" > 0 AND {$alias}.\"CON_Minimo_Porcentaje\" > 0 "
            ."THEN CEIL({$alias}.\"CON_Stock_Objetivo\" * {$alias}.\"CON_Minimo_Porcentaje\" / 100) ELSE NVL({$alias}.\"CON_Stock_Minimo\", 0) END";
    }

    /** "Below its minimum": watched (minimum > 0) and at or under it. */
    public static function low(string $alias): string
    {
        $min = self::minimum($alias);

        return "({$min} > 0 AND {$alias}.\"CON_Stock_Actual\" <= {$min})";
    }
}

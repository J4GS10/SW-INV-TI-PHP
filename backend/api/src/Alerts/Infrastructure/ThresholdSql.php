<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

use App\Alerts\Domain\ThresholdKey;

/**
 * A threshold in force written as SQL, for the screens that list what is below it (dashboard,
 * attention tray) with the same values the alerts use: the subject's value, else the site's, else
 * the global one (resolved beforehand and passed as a number).
 */
final class ThresholdSql
{
    public static function value(ThresholdKey $key, int $global, ?string $siteExpr = null, ?string $subjectExpr = null): string
    {
        $sql = (string) $global;
        if (null !== $siteExpr && $key->bySite()) {
            $sql = "NVL((SELECT ts.THR_VALUE FROM ALR_THRESHOLD ts WHERE ts.THR_KEY = '{$key->value}' AND ts.THR_SED_SITE = {$siteExpr} AND ts.THR_SUBJECT IS NULL), {$sql})";
        }
        if (null !== $subjectExpr && null !== $key->subject()) {
            $sql = "NVL((SELECT to2.THR_VALUE FROM ALR_THRESHOLD to2 WHERE to2.THR_KEY = '{$key->value}' AND to2.THR_SUBJECT = {$subjectExpr} AND to2.THR_SED_SITE IS NULL), {$sql})";
        }

        return $sql;
    }
}

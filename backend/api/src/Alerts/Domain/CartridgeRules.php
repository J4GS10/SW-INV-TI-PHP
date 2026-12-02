<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

use App\Dominio\ErrorDominio;

/**
 * Life of a cartridge in a printer. A DEDICADO one (original, single use) starts full; a RECARGABLE
 * one starts and is refilled at the level the technician writes down, since a refill may not fill it.
 * A reading can only go down (ink is not created by reading it); going up is a refill, and only a
 * refillable cartridge can be refilled.
 */
final class CartridgeRules
{
    public const string DEDICATED = 'DEDICADO';
    public const string REFILLABLE = 'RECARGABLE';
    public const array TYPES = [self::DEDICATED, self::REFILLABLE];
    public const array REMOVAL_REASONS = ['AGOTADO', 'DANADO', 'CAMBIO'];

    /** Level on installation; null means the level is required and missing. */
    public static function installLevel(string $type, ?int $given): ?int
    {
        if (self::DEDICATED === $type) {
            return 100;
        }

        return null === $given ? null : self::clamp($given);
    }

    /**
     * Points used since the previous reading.
     *
     * @throws ErrorDominio LEVEL_ABOVE_PREVIOUS when the reading goes up
     */
    public static function used(int $previous, int $level): int
    {
        if ($level > $previous) {
            throw ErrorDominio::noProcesable('LEVEL_ABOVE_PREVIOUS');
        }

        return $previous - $level;
    }

    /** @throws ErrorDominio CARTRIDGE_NOT_REFILLABLE | REFILL_BELOW_CURRENT */
    public static function refill(string $type, int $current, int $level): int
    {
        if (self::REFILLABLE !== $type) {
            throw ErrorDominio::noProcesable('CARTRIDGE_NOT_REFILLABLE');
        }
        if ($level <= $current) {
            throw ErrorDominio::noProcesable('REFILL_BELOW_CURRENT');
        }

        return self::clamp($level);
    }

    public static function clamp(int $level): int
    {
        return max(0, min(100, $level));
    }
}

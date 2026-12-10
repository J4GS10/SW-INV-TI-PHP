<?php

declare(strict_types=1);

namespace App\Network\Domain;

use App\Dominio\ErrorDominio;

/** A hardware address in its single spelling: «aa-bb-cc-dd-ee-ff», «aabb.ccdd.eeff» or «AABBCCDDEEFF» → «AA:BB:CC:DD:EE:FF». */
final class MacAddress
{
    /** @throws ErrorDominio 422 INVALID_MAC_ADDRESS */
    public static function normalize(string $value): string
    {
        $hex = strtoupper((string) preg_replace('/[\s:.\-]/', '', $value));
        if (1 !== preg_match('/^[0-9A-F]{12}$/', $hex) || '000000000000' === $hex || 'FFFFFFFFFFFF' === $hex) {
            throw ErrorDominio::noProcesable('INVALID_MAC_ADDRESS');
        }

        return implode(':', str_split($hex, 2));
    }

    /** What to look for when someone types part of a MAC in any spelling («aabb.cc» → «AA:BB:CC»); null if it is not one. */
    public static function fragment(string $text): ?string
    {
        $hex = strtoupper((string) preg_replace('/[\s:.\-]/', '', $text));

        return 1 === preg_match('/^(?:[0-9A-F]{2}){3,6}$/', $hex) ? implode(':', str_split($hex, 2)) : null;
    }
}

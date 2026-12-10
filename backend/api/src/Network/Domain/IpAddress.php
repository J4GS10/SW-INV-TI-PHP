<?php

declare(strict_types=1);

namespace App\Network\Domain;

use App\Dominio\ErrorDominio;

/** An IP address in its single spelling: «192.168.001.010» → «192.168.1.10»; IPv6 in its short lower-case form. */
final class IpAddress
{
    /** @throws ErrorDominio 422 INVALID_IP_ADDRESS */
    public static function normalize(string $value): string
    {
        $value = trim($value);
        if (1 === preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/', $value, $octets)) {
            $value = implode('.', array_map('intval', \array_slice($octets, 1)));
        }
        $packed = false === filter_var($value, \FILTER_VALIDATE_IP) ? false : inet_pton($value);
        $short = false === $packed ? false : inet_ntop($packed);
        if (false === $short || \in_array($short, ['0.0.0.0', '255.255.255.255', '::'], true)) {
            throw ErrorDominio::noProcesable('INVALID_IP_ADDRESS');
        }

        return strtolower($short);
    }
}

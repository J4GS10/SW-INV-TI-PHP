<?php

declare(strict_types=1);

namespace App\GoodsReceipt\Domain;

/** Validates one atomic specification value against its data type, range and allowed values. */
final class SpecificationValue
{
    /**
     * One value per entry: «SSD, NVMe; HDD» becomes three. A comma between digits is a decimal («2,5») and stays.
     *
     * @return list<string>
     */
    public static function splitList(string $text): array
    {
        $parts = preg_split('/[;|\r\n]+|(?<!\d),|,(?!\d)/u', $text) ?: [];

        return array_values(array_filter(array_map(trim(...), $parts), static fn (string $part): bool => '' !== $part));
    }

    /**
     * @param list<string>|null $allowed values from the catalog; null or empty means free
     *
     * @return string the normalized value
     *
     * @throws \InvalidArgumentException with the error code as message
     */
    public static function normalize(string $dataType, ?float $min, ?float $max, ?array $allowed, string $value): string
    {
        $value = trim($value);
        if ('' === $value) {
            throw new \InvalidArgumentException('SPECIFICATION_VALUE_REQUIRED');
        }
        if (null !== $allowed && [] !== $allowed) {
            foreach ($allowed as $option) {
                if (0 === strcasecmp($option, $value)) {
                    return $option;
                }
            }
            // A closed list is also matched without spaces, hyphens or accents: «lpddr-4x» is «LPDDR4X».
            $loose = \App\Components\Domain\ComponentKey::loose($value);
            foreach ($allowed as $option) {
                if ('' !== $loose && \App\Components\Domain\ComponentKey::loose($option) === $loose) {
                    return $option;
                }
            }

            throw new \InvalidArgumentException('SPECIFICATION_VALUE_NOT_ALLOWED');
        }

        return match ($dataType) {
            'NUMBER' => self::number($min, $max, $value),
            'BOOLEAN' => self::boolean($value),
            'IP' => self::ipAddress($value),
            'MAC' => self::macAddress($value),
            'IMEI' => self::imei($value),
            'PHONE' => self::phoneLine($value),
            // A catalog with nothing in it accepts nothing: the component is added to the catalog first.
            'LIST', 'CATALOG' => throw new \InvalidArgumentException('SPECIFICATION_VALUE_NOT_ALLOWED'),
            default => mb_substr($value, 0, 255),
        };
    }

    private static function number(?float $min, ?float $max, string $value): string
    {
        // Atomic: «16GB DDR4» is not a number; the unit and the technology are kept apart.
        if (1 !== preg_match('/^\d+(\.\d+)?$/', $value)) {
            throw new \InvalidArgumentException('SPECIFICATION_VALUE_NOT_A_NUMBER');
        }
        $number = (float) $value;
        if ((null !== $min && $number < $min) || (null !== $max && $number > $max)) {
            throw new \InvalidArgumentException('SPECIFICATION_VALUE_OUT_OF_RANGE');
        }

        return $value;
    }

    /** Data types that identify one unit: never a factory value of a model, and never repeated between assets in service. */
    public const array PER_UNIT = ['IP', 'MAC', 'IMEI', 'PHONE'];

    /** «5555-1234», «+502 5555 1234» or «(502) 55551234» → «+50255551234» (E.164, the same as people's phones). */
    private static function phoneLine(string $value): string
    {
        return \App\Dominio\Telefono::desdeTexto($value)?->e164() ?? throw new \InvalidArgumentException('SPECIFICATION_VALUE_INVALID_PHONE');
    }

    /** «192.168.001.010» → «192.168.1.10»; an IPv6 address in its short lower-case form. */
    private static function ipAddress(string $value): string
    {
        if (1 === preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/', $value, $octets)) {
            $parts = array_map('intval', \array_slice($octets, 1));
            foreach ($parts as $octet) {
                if ($octet > 255) {
                    throw new \InvalidArgumentException('SPECIFICATION_VALUE_INVALID_IP');
                }
            }

            return implode('.', $parts);
        }
        if (false !== filter_var($value, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6)) {
            $packed = inet_pton($value);
            $short = false === $packed ? false : inet_ntop($packed);
            if (false !== $short) {
                return strtolower($short);
            }
        }

        throw new \InvalidArgumentException('SPECIFICATION_VALUE_INVALID_IP');
    }

    /** «aa-bb-cc-dd-ee-ff», «aabb.ccdd.eeff» or «AABBCCDDEEFF» → «AA:BB:CC:DD:EE:FF». */
    private static function macAddress(string $value): string
    {
        $hex = strtoupper((string) preg_replace('/[\s:.\-]/', '', $value));
        if (1 !== preg_match('/^[0-9A-F]{12}$/', $hex) || '000000000000' === $hex || 'FFFFFFFFFFFF' === $hex) {
            throw new \InvalidArgumentException('SPECIFICATION_VALUE_INVALID_MAC');
        }

        return implode(':', str_split($hex, 2));
    }

    /** 15 digits whose last one is the Luhn check digit, as printed on the box or shown by *#06#. */
    private static function imei(string $value): string
    {
        $digits = (string) preg_replace('/[\s\-\/.]/', '', $value);
        if (1 !== preg_match('/^\d{15}$/', $digits)) {
            throw new \InvalidArgumentException('SPECIFICATION_VALUE_INVALID_IMEI');
        }
        $sum = 0;
        foreach (str_split(strrev($digits)) as $i => $digit) {
            $n = (int) $digit * (1 === $i % 2 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }
        if (0 !== $sum % 10) {
            throw new \InvalidArgumentException('SPECIFICATION_VALUE_INVALID_IMEI');
        }

        return $digits;
    }

    private static function boolean(string $value): string
    {
        return match (mb_strtolower($value)) {
            'sí', 'si', 'yes', 'true', '1' => 'Sí',
            'no', 'false', '0' => 'No',
            default => throw new \InvalidArgumentException('SPECIFICATION_VALUE_NOT_A_BOOLEAN'),
        };
    }
}

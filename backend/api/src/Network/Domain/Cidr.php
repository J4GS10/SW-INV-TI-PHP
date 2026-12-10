<?php

declare(strict_types=1);

namespace App\Network\Domain;

use App\Dominio\ErrorDominio;

/** A network range such as «192.168.1.0/24»; the host part is dropped, so «192.168.1.77/24» is the same range. */
final readonly class Cidr
{
    private function __construct(private string $network, public int $prefix)
    {
    }

    /** @throws ErrorDominio 422 INVALID_NETWORK_RANGE */
    public static function parse(string $text): self
    {
        if (1 !== preg_match('#^\s*([0-9a-fA-F:.]+)\s*/\s*(\d{1,3})\s*$#', $text, $parts)) {
            throw ErrorDominio::noProcesable('INVALID_NETWORK_RANGE');
        }
        $packed = false === filter_var($parts[1], \FILTER_VALIDATE_IP) ? false : inet_pton($parts[1]);
        $prefix = (int) $parts[2];
        if (false === $packed || $prefix < 1 || $prefix > \strlen($packed) * 8) {
            throw ErrorDominio::noProcesable('INVALID_NETWORK_RANGE');
        }

        return new self($packed & self::mask(\strlen($packed), $prefix), $prefix);
    }

    public function contains(string $ip): bool
    {
        $packed = inet_pton($ip);

        return false !== $packed && \strlen($packed) === \strlen($this->network)
            && ($packed & self::mask(\strlen($packed), $this->prefix)) === $this->network;
    }

    public function text(): string
    {
        return inet_ntop($this->network).'/'.$this->prefix;
    }

    private static function mask(int $bytes, int $prefix): string
    {
        $mask = '';
        for ($i = 0; $i < $bytes; ++$i) {
            $bits = max(0, min(8, $prefix - $i * 8));
            $mask .= \chr((0xFF << (8 - $bits)) & 0xFF);
        }

        return $mask;
    }
}

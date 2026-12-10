<?php

declare(strict_types=1);

namespace App\Network\Domain;

use App\Dominio\ErrorDominio;

/**
 * One network interface as it is stored. A reserved address is tied to its MAC; a static one is written on the
 * device itself; with DHCP the address changes on its own and is not recorded.
 */
final readonly class InterfaceData
{
    public const array KINDS = ['ETHERNET', 'WIFI', 'ADAPTER', 'OTHER'];
    public const string DHCP = 'DHCP';
    public const string RESERVED = 'RESERVED';
    public const array IP_MODES = [self::RESERVED, 'STATIC', self::DHCP];

    private function __construct(public string $kind, public ?string $mac, public string $ipMode, public ?string $ip, public ?string $notes)
    {
    }

    /** @throws ErrorDominio 422 with the reason */
    public static function of(string $kind, ?string $mac, string $ipMode, ?string $ip, ?string $notes = null): self
    {
        if (!\in_array($kind, self::KINDS, true) || !\in_array($ipMode, self::IP_MODES, true)) {
            throw ErrorDominio::noProcesable('NETWORK_INTERFACE_INVALID');
        }
        $mac = '' === trim((string) $mac) ? null : MacAddress::normalize((string) $mac);
        $ip = self::DHCP === $ipMode || '' === trim((string) $ip) ? null : IpAddress::normalize((string) $ip);
        if (self::DHCP !== $ipMode && null === $ip) {
            throw ErrorDominio::noProcesable('NETWORK_IP_REQUIRED');
        }
        if (null === $mac && 'STATIC' !== $ipMode) {
            throw ErrorDominio::noProcesable('NETWORK_MAC_REQUIRED');
        }

        return new self($kind, $mac, $ipMode, $ip, '' === trim((string) $notes) ? null : trim((string) $notes));
    }

    /** «ETHERNET · AA:BB:CC:DD:EE:FF · 192.168.1.20 (RESERVED)», for the history of the asset. */
    public function summary(): string
    {
        return self::describe($this->kind, $this->mac, $this->ipMode, $this->ip);
    }

    public static function describe(string $kind, ?string $mac, string $ipMode, ?string $ip): string
    {
        return implode(' · ', array_filter([$kind, $mac, null === $ip ? $ipMode : "{$ip} ({$ipMode})"], static fn (?string $p): bool => null !== $p));
    }
}

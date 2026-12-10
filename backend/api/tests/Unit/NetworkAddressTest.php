<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\ErrorDominio;
use App\Network\Domain\Cidr;
use App\Network\Domain\InterfaceData;
use App\Network\Domain\IpAddress;
use App\Network\Domain\MacAddress;
use PHPUnit\Framework\TestCase;

/** Addresses in one spelling, ranges that know what they contain and the rules of each way of getting an address. */
final class NetworkAddressTest extends TestCase
{
    public function testAnAddressIsStoredInItsSingleSpelling(): void
    {
        self::assertSame('192.168.1.10', IpAddress::normalize(' 192.168.001.010 '));
        self::assertSame('2001:db8::1', IpAddress::normalize('2001:0DB8:0000:0000:0000:0000:0000:0001'));
        foreach (['aa-bb-cc-dd-ee-0f', 'aabb.ccdd.ee0f', 'AABBCCDDEE0F', 'AA:BB:CC:DD:EE:0F'] as $typed) {
            self::assertSame('AA:BB:CC:DD:EE:0F', MacAddress::normalize($typed));
        }
    }

    public function testAMalformedAddressIsRefused(): void
    {
        foreach (['192.168.1.256', 'impresora-1', '0.0.0.0', '10.0.0', ''] as $wrong) {
            self::assertSame('INVALID_IP_ADDRESS', self::error(static fn () => IpAddress::normalize($wrong)), $wrong);
        }
        foreach (['AA:BB:CC:DD:EE', '00:00:00:00:00:00', 'ff-ff-ff-ff-ff-ff'] as $wrong) {
            self::assertSame('INVALID_MAC_ADDRESS', self::error(static fn () => MacAddress::normalize($wrong)), $wrong);
        }
        foreach (['192.168.1.0', '192.168.1.0/33', '192.168.1.0/0', 'red/24', '300.1.1.0/24'] as $wrong) {
            self::assertSame('INVALID_NETWORK_RANGE', self::error(static fn () => Cidr::parse($wrong)), $wrong);
        }
    }

    public function testARangeDropsTheHostPartAndKnowsWhatItContains(): void
    {
        $range = Cidr::parse('192.168.5.77/22');
        self::assertSame('192.168.4.0/22', $range->text());
        self::assertTrue($range->contains('192.168.7.255'));
        self::assertFalse($range->contains('192.168.8.1'));
        self::assertFalse($range->contains('2001:db8::1'));
        self::assertTrue(Cidr::parse('2001:db8::/32')->contains('2001:db8:1::5'));
        self::assertTrue(Cidr::parse('10.0.0.9/32')->contains('10.0.0.9'));
    }

    public function testPartOfAMacIsFoundInAnySpelling(): void
    {
        self::assertSame('AA:BB:CC', MacAddress::fragment('aabb.cc'));
        self::assertNull(MacAddress::fragment('laptop'));
        self::assertNull(MacAddress::fragment('aab'));
    }

    public function testEachWayOfGettingAnAddressAsksForWhatItNeeds(): void
    {
        self::assertSame('NETWORK_MAC_REQUIRED', self::error(static fn () => InterfaceData::of('WIFI', null, 'RESERVED', '10.0.0.5')));
        self::assertSame('NETWORK_IP_REQUIRED', self::error(static fn () => InterfaceData::of('WIFI', 'AABBCCDDEE01', 'STATIC', ' ')));
        self::assertSame('NETWORK_MAC_REQUIRED', self::error(static fn () => InterfaceData::of('WIFI', '', 'DHCP', null)));
        self::assertNull(InterfaceData::of('ETHERNET', 'AABBCCDDEE01', 'DHCP', '10.0.0.5')->ip, 'A DHCP address changes on its own: it is not kept.');
        self::assertSame('ETHERNET · AA:BB:CC:DD:EE:01 · 10.0.0.5 (RESERVED)', InterfaceData::of('ETHERNET', 'AABBCCDDEE01', 'RESERVED', '10.0.0.5')->summary());
    }

    /** @param \Closure(): mixed $action */
    private static function error(\Closure $action): string
    {
        try {
            $action();
        } catch (ErrorDominio $e) {
            return $e->detalle;
        }

        return '';
    }
}

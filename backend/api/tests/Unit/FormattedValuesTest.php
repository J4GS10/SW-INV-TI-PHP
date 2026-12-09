<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Catalogo\Domain\StandardSpecifications;
use App\Dominio\ErrorDominio;
use App\Dominio\IdentificadoresActivo;
use App\Dominio\NitGuatemala;
use App\GoodsReceipt\Domain\SpecificationValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** One spelling for each value that identifies a device: IP, MAC, IMEI, hostname and serial number. */
final class FormattedValuesTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> data type, typed, stored */
    public static function accepted(): iterable
    {
        yield 'IPv4 with leading zeros' => ['IP', ' 192.168.001.010 ', '192.168.1.10'];
        yield 'IPv6 in its short form' => ['IP', '2001:0DB8:0000:0000:0000:0000:0000:0001', '2001:db8::1'];
        yield 'MAC with hyphens' => ['MAC', 'aa-bb-cc-dd-ee-0f', 'AA:BB:CC:DD:EE:0F'];
        yield 'MAC in Cisco notation' => ['MAC', 'aabb.ccdd.ee0f', 'AA:BB:CC:DD:EE:0F'];
        yield 'MAC without separators' => ['MAC', 'AABBCCDDEE0F', 'AA:BB:CC:DD:EE:0F'];
        yield 'IMEI with spaces' => ['IMEI', '49 015420 323751 8', '490154203237518'];
        yield 'yes in English' => ['BOOLEAN', 'yes', 'Sí'];
        yield 'local phone line' => ['PHONE', '5555-1234', '+50255551234'];
        yield 'foreign phone line' => ['PHONE', '+52 55 1234 5678', '+525512345678'];
        yield 'page counter' => ['NUMBER', '125000', '125000'];
    }

    #[DataProvider('accepted')]
    public function testAValueIsStoredInItsSingleSpelling(string $dataType, string $typed, string $stored): void
    {
        self::assertSame($stored, SpecificationValue::normalize($dataType, 0, 999999999, null, $typed));
    }

    /** @return iterable<string, array{string, string, string}> data type, typed, error */
    public static function refused(): iterable
    {
        yield 'octet over 255' => ['IP', '192.168.1.256', 'SPECIFICATION_VALUE_INVALID_IP'];
        yield 'host name as IP' => ['IP', 'impresora-1', 'SPECIFICATION_VALUE_INVALID_IP'];
        yield 'short MAC' => ['MAC', 'AA:BB:CC:DD:EE', 'SPECIFICATION_VALUE_INVALID_MAC'];
        yield 'empty MAC' => ['MAC', '00:00:00:00:00:00', 'SPECIFICATION_VALUE_INVALID_MAC'];
        yield 'broadcast MAC' => ['MAC', 'ff-ff-ff-ff-ff-ff', 'SPECIFICATION_VALUE_INVALID_MAC'];
        yield 'IMEI with a wrong check digit' => ['IMEI', '490154203237519', 'SPECIFICATION_VALUE_INVALID_IMEI'];
        yield 'IMEI too short' => ['IMEI', '49015420323751', 'SPECIFICATION_VALUE_INVALID_IMEI'];
        yield 'power with its unit' => ['NUMBER', '1500 VA', 'SPECIFICATION_VALUE_NOT_A_NUMBER'];
        yield 'short phone line' => ['PHONE', '5555', 'SPECIFICATION_VALUE_INVALID_PHONE'];
    }

    #[DataProvider('refused')]
    public function testAMalformedValueIsRefusedWithItsReason(string $dataType, string $typed, string $error): void
    {
        $this->expectExceptionMessage($error);
        SpecificationValue::normalize($dataType, 0, 999999999, null, $typed);
    }

    public function testAClosedListAcceptsItsValuesWrittenAnyWay(): void
    {
        self::assertSame('LPDDR4X', SpecificationValue::normalize('LIST', null, null, StandardSpecifications::RAM_TYPES, 'lpddr-4x'));
        self::assertSame('NVMe PCIe 4.0', SpecificationValue::normalize('LIST', null, null, StandardSpecifications::DISK_INTERFACES, 'nvme pcie 4.0'));
        $this->expectExceptionMessage('SPECIFICATION_VALUE_NOT_ALLOWED');
        SpecificationValue::normalize('LIST', null, null, StandardSpecifications::RAM_TYPES, 'DDR6');
    }

    public function testEveryStandardDefinitionIsConsistent(): void
    {
        foreach (StandardSpecifications::DEFINITIONS as $name => [$type, , $min, $max, $list]) {
            self::assertContains($type, ['TEXT', 'NUMBER', 'LIST', 'BOOLEAN', 'CATALOG', 'IP', 'MAC', 'IMEI', 'PHONE'], $name);
            self::assertSame('LIST' === $type, null !== $list, "{$name}: only a list has values");
            self::assertSame('NUMBER' === $type, null !== $min && null !== $max, "{$name}: only a number has a range");
        }
        self::assertSame(['IP', 'MAC', 'IMEI', 'PHONE'], SpecificationValue::PER_UNIT);
    }

    public function testAHostnameIsUpperCaseAndAValidNetworkName(): void
    {
        self::assertSame('PC-VENTAS01', IdentificadoresActivo::hostname(' pc-ventas01 '));
        self::assertSame('SRV01.EMPRESA.LOCAL', IdentificadoresActivo::hostname('srv01.empresa.local'));
        foreach (['PC VENTAS', '-PC01', 'PC01-', 'PC_01', 'PC#1', str_repeat('A', 64)] as $wrong) {
            try {
                IdentificadoresActivo::hostname($wrong);
                self::fail("«{$wrong}» is not a hostname");
            } catch (ErrorDominio $e) {
                self::assertSame('INVALID_HOSTNAME', $e->detalle);
            }
        }
    }

    public function testAGuatemalanNitHasItsCheckDigitAndOneSpelling(): void
    {
        self::assertSame('0', NitGuatemala::verificador('123456'));
        self::assertSame('K', NitGuatemala::verificador('6'));
        self::assertSame('123456-0', NitGuatemala::normalizar(' 1.234.56-0 '));
        self::assertSame('6-K', NitGuatemala::normalizar('6k'));
        foreach (['123456-1', 'CF', 'B1234567', ''] as $wrong) {
            try {
                NitGuatemala::normalizar($wrong);
                self::fail("«{$wrong}» is not a NIT");
            } catch (ErrorDominio $e) {
                self::assertSame('SUPPLIER_TAX_ID_INVALID', $e->detalle);
            }
        }
    }

    public function testASerialNumberHasNoSpacesAndIsUpperCase(): void
    {
        self::assertSame('5CD1234XYZ', IdentificadoresActivo::serie(' 5cd 1234 xyz '));
        self::assertSame(['ACT_Hostname' => 'PC01', 'ACT_Serie_Fabricante' => 'SN-01', 'ACT_Costo' => 10],
            IdentificadoresActivo::normalizar(['ACT_Hostname' => 'pc01', 'ACT_Serie_Fabricante' => 'sn-01', 'ACT_Costo' => 10]));
        self::assertSame(['ACT_Hostname' => null], IdentificadoresActivo::normalizar(['ACT_Hostname' => null]));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\NitGuatemala;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/**
 * Data that identifies a device keeps a single spelling and is not repeated: MAC and IMEI in the whole company,
 * IP within a site, hostname as a network name, and suppliers by name and tax id.
 */
final class FormattedDataTest extends PruebaApi
{
    private int $site;
    private int $otherSite;
    private int $type;
    private int $model;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Formatos '.D::sufijo());
        $this->otherSite = D::crearSede('Formatos B '.D::sufijo());
        $this->type = I::tipo('COMPUTO');
        $this->model = I::modelo($this->type);
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site, $this->otherSite]]));
    }

    public function testAMacIsStoredInOneSpellingAndNotRepeatedBetweenDevicesInService(): void
    {
        $mac = $this->specification('MAC');
        $hex = strtoupper(bin2hex(random_bytes(6)));
        $first = $this->asset($this->site);
        $saved = $this->ok(201, 'POST', "/api/v1/core/activos/{$first}/especificaciones",
            ['TES_Tipo_Especificacion' => $mac, 'ESP_Valor' => strtolower(implode('-', str_split($hex, 2)))], $this->admin);
        self::assertSame(implode(':', str_split($hex, 2)), $saved['ESP_Valor']);

        // Another spelling of the same MAC, even in another site, is the same card.
        $second = $this->asset($this->otherSite);
        self::assertSame([409, 'MAC_ADDRESS_ALREADY_EXISTS'], $this->detalle('POST', "/api/v1/core/activos/{$second}/especificaciones",
            ['TES_Tipo_Especificacion' => $mac, 'ESP_Valor' => $hex], $this->admin));
        self::assertSame([422, 'SPECIFICATION_VALUE_INVALID_MAC'], $this->detalle('POST', "/api/v1/core/activos/{$second}/especificaciones",
            ['TES_Tipo_Especificacion' => $mac, 'ESP_Valor' => 'AA:BB:CC'], $this->admin));
        // The asset that owns it may save it again.
        $this->ok(204, 'PATCH', "/api/v1/core/especificaciones/{$saved['ESP_Especificacion']}", ['ESP_Valor' => $hex], $this->admin);
    }

    public function testAnIpIsUniqueWithinASiteButMayRepeatInAnotherSiteNetwork(): void
    {
        $ip = $this->specification('IP');
        $address = '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
        $this->ok(201, 'POST', "/api/v1/core/activos/{$this->asset($this->site)}/especificaciones", ['TES_Tipo_Especificacion' => $ip, 'ESP_Valor' => $address], $this->admin);
        self::assertSame([409, 'IP_ADDRESS_ALREADY_EXISTS'], $this->detalle('POST', "/api/v1/core/activos/{$this->asset($this->site)}/especificaciones",
            ['TES_Tipo_Especificacion' => $ip, 'ESP_Valor' => $address], $this->admin));
        $this->ok(201, 'POST', "/api/v1/core/activos/{$this->asset($this->otherSite)}/especificaciones", ['TES_Tipo_Especificacion' => $ip, 'ESP_Valor' => $address], $this->admin);
    }

    public function testAPerUnitValueIsNeverAFactoryValueOfTheModel(): void
    {
        $mac = $this->specification('MAC');
        self::assertSame([422, 'SPECIFICATION_VALUE_PER_UNIT'], $this->detalle('PUT', "/api/v1/goods-receipts/catalog/models/{$this->model}/spec-defaults",
            ['values' => [(string) $mac => 'AA:BB:CC:DD:EE:01']], $this->admin));
    }

    public function testTheHostnameAndTheSerialKeepOneSpelling(): void
    {
        $host = 'pc-'.strtolower(substr(D::sufijo(), -6));
        $asset = $this->ok(201, 'POST', '/api/v1/core/activos', $this->assetBody($this->site, ['ACT_Hostname' => " {$host} ", 'ACT_Serie_Fabricante' => 'sn '.D::sufijo()]), $this->admin);
        self::assertSame(strtoupper($host), $asset['ACT_Hostname']);
        self::assertStringNotContainsString(' ', $asset['ACT_Serie_Fabricante']);
        self::assertSame(strtoupper($asset['ACT_Serie_Fabricante']), $asset['ACT_Serie_Fabricante']);
        self::assertSame([400, 'INVALID_HOSTNAME'], $this->detalle('POST', '/api/v1/core/activos', $this->assetBody($this->site, ['ACT_Hostname' => 'PC VENTAS']), $this->admin));
    }

    public function testASupplierIsNotRepeatedByNameOrTaxIdSpelledDifferently(): void
    {
        $suffix = substr(D::sufijo(), -6);
        $number = (string) random_int(1000000, 9999999);
        $nit = $number.NitGuatemala::verificador($number);
        $created = $this->ok(201, 'POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => "Intelaf {$suffix}, S.A.", 'PRV_Identificacion_Fiscal' => $nit], $this->admin);
        self::assertSame($number.'-'.substr($nit, -1), $created['PRV_Identificacion_Fiscal'], 'Se guarda como 1234567-8.');
        self::assertSame([400, 'SUPPLIER_TAX_ID_INVALID'], $this->detalle('POST', '/api/v1/compras/proveedores',
            ['PRV_Nombre' => "Mal {$suffix}", 'PRV_Identificacion_Fiscal' => $number.((int) substr($nit, -1) + 1) % 10], $this->admin));
        // A foreign supplier keeps its own tax id.
        $this->ok(201, 'POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => "Proveedor MX {$suffix}", 'PRV_Identificacion_Fiscal' => 'XAXX010101'.substr($suffix, 0, 3),
            'PRV_Telefono_Pais' => '52', 'PRV_Telefono_Numero' => '5512345678'], $this->admin);
        self::assertSame([409, 'SUPPLIER_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => "INTELAF {$suffix} SA"], $this->admin));
        self::assertSame([409, 'SUPPLIER_TAX_ID_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/compras/proveedores',
            ['PRV_Nombre' => "Otro {$suffix}", 'PRV_Identificacion_Fiscal' => $number.' '.substr($nit, -1)], $this->admin));
    }

    private function specification(string $dataType): int
    {
        $name = "{$dataType} prueba ".D::sufijo();
        D::conexion()->executeStatement('INSERT INTO "INV_TIPO_ESPECIFICACION" ("TES_Nombre", "TES_Data_Type") VALUES (:n, :d)', ['n' => $name, 'd' => $dataType]);

        return (int) D::conexion()->fetchOne('SELECT "TES_Tipo_Especificacion" FROM "INV_TIPO_ESPECIFICACION" WHERE "TES_Nombre" = :n', ['n' => $name]);
    }

    private function asset(int $site): string
    {
        return $this->ok(201, 'POST', '/api/v1/core/activos', $this->assetBody($site), $this->admin)['ACT_Activo'];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function assetBody(int $site, array $extra = []): array
    {
        return ['ACT_Serie_Fabricante' => 'FMT-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $this->model,
            'TAC_Tipo_Activo' => $this->type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $site, ...$extra];
    }
}

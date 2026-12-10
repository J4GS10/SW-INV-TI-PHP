<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\NitGuatemala;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/**
 * Data that identifies a device keeps a single spelling and is not repeated: both IMEI in the whole company,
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

    public function testNeitherImeiOfAPhoneIsRepeatedInAnotherOneNorInItself(): void
    {
        [$first, $second] = [$this->specification('IMEI'), $this->specification('IMEI')];
        [$a, $b] = [self::imei(), self::imei()];
        $phone = $this->asset($this->site);
        $this->ok(201, 'POST', "/api/v1/core/activos/{$phone}/especificaciones", ['TES_Tipo_Especificacion' => $first, 'ESP_Valor' => $a], $this->admin);
        self::assertSame([409, 'IMEI_ALREADY_EXISTS'], $this->detalle('POST', "/api/v1/core/activos/{$phone}/especificaciones",
            ['TES_Tipo_Especificacion' => $second, 'ESP_Valor' => $a], $this->admin));
        $saved = $this->ok(201, 'POST', "/api/v1/core/activos/{$phone}/especificaciones", ['TES_Tipo_Especificacion' => $second, 'ESP_Valor' => $b], $this->admin);
        // The IMEI 2 of one phone cannot be the IMEI 1 of another, even in another site.
        self::assertSame([409, 'IMEI_ALREADY_EXISTS'], $this->detalle('POST', "/api/v1/core/activos/{$this->asset($this->otherSite)}/especificaciones",
            ['TES_Tipo_Especificacion' => $first, 'ESP_Valor' => $b], $this->admin));
        // The phone that owns it may save it again.
        $this->ok(204, 'PATCH', "/api/v1/core/especificaciones/{$saved['ESP_Especificacion']}", ['ESP_Valor' => $b], $this->admin);
    }

    public function testAPerUnitValueIsNeverAFactoryValueOfTheModel(): void
    {
        $imei = $this->specification('IMEI');
        self::assertSame([422, 'SPECIFICATION_VALUE_PER_UNIT'], $this->detalle('PUT', "/api/v1/goods-receipts/catalog/models/{$this->model}/spec-defaults",
            ['values' => [(string) $imei => self::imei()]], $this->admin));
    }

    /** A random IMEI with its Luhn check digit. */
    private static function imei(): string
    {
        $base = '35'.str_pad((string) random_int(0, 999999999999), 12, '0', \STR_PAD_LEFT);
        $sum = 0;
        foreach (str_split(strrev($base)) as $i => $digit) {
            $n = (int) $digit * (0 === $i % 2 ? 2 : 1);
            $sum += $n > 9 ? $n - 9 : $n;
        }

        return $base.((10 - $sum % 10) % 10);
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

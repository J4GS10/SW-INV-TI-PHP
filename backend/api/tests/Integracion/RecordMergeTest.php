<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/** Two suppliers or two models that are the same one become one, after showing what moves, what differs and what stops it. */
final class RecordMergeTest extends PruebaApi
{
    private int $site;
    private int $type;
    private string $admin;
    private string $purchasing;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Uniones '.D::sufijo());
        $this->type = I::tipo('COMPUTO');
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $this->purchasing = $this->tokenDe(D::crearUsuario(['rol' => 'COMPRAS', 'global' => true]));
    }

    public function testMergingSuppliersMovesTheirRecordsAndCompletesTheTarget(): void
    {
        $from = $this->supplier(['PRV_Identificacion_Fiscal' => 'EX'.D::sufijo(), 'PRV_Contacto' => 'Ana Pérez', 'PRV_Email' => 'ventas@viejo.example', 'PRV_Direccion' => 'Zona 1']);
        $into = $this->supplier(['PRV_Contacto' => 'ana perez', 'PRV_Email' => 'ventas@nuevo.example', 'PRV_Direccion' => 'Zona 10']);
        $asset = $this->asset($this->model('Uno '.D::sufijo()), ['PRV_Proveedor' => $from]);
        $this->receipt($from, 'F-'.D::sufijo());
        $route = "/api/v1/compras/proveedores/{$from}/merge/{$into}";

        $preview = $this->ok(200, 'GET', $route, token: $this->purchasing);
        self::assertSame(['INV_ACTIVO.PRV_Proveedor' => 1, 'PUR_GOODS_RECEIPT.GRC_PRV_SUPPLIER' => 1], $preview['conteos']);
        // The contact is the same name written otherwise: nothing to choose.
        self::assertSame(['tax_id' => null, 'email' => 'ventas@nuevo.example', 'address' => 'Zona 10'], array_column($preview['fields'], 'into', 'key'));
        self::assertSame([], $preview['clashes']);

        $body = [...$this->versions($preview), 'take' => ['address']];
        self::assertSame([422, 'CATALOG_MERGE_FIELD_INVALID'], $this->detalle('POST', $route, [...$body, 'take' => ['contact']], $this->purchasing));
        self::assertSame([412, 'RECORD_CHANGED_BY_ANOTHER_USER'], $this->detalle('POST', $route, [...$body, 'into_version' => $preview['into']['version'] + 1], $this->purchasing));
        $this->ok(200, 'POST', $route, $body, $this->purchasing);

        $merged = $this->ok(200, 'GET', "/api/v1/compras/proveedores/{$into}", token: $this->purchasing);
        self::assertSame([$preview['fields'][0]['from'], 'ventas@nuevo.example', 'Zona 1'], [$merged['PRV_Identificacion_Fiscal'], $merged['PRV_Email'], $merged['PRV_Direccion']]);
        self::assertSame($into, (int) D::conexion()->fetchOne('SELECT "PRV_Proveedor" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => str_replace('-', '', $asset)]));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM PUR_GOODS_RECEIPT WHERE GRC_PRV_SUPPLIER = :p', ['p' => $into]));
        self::assertSame([404, 'SUPPLIER_NOT_FOUND'], $this->detalle('GET', "/api/v1/compras/proveedores/{$from}", token: $this->purchasing));
        self::assertSame([404, 'SUPPLIER_NOT_FOUND'], $this->detalle('POST', $route, $body, $this->purchasing));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'CATALOG_MERGE\' AND "AUD_Entidad_Afectada" = \'INV_PROVEEDOR\' '
            .'AND JSON_VALUE("AUD_Snapshot_JSON", \'$.origen\') = :o', ['o' => (string) $from]));
    }

    public function testADocumentRegisteredWithBothSuppliersStopsTheMergeAndIsNamed(): void
    {
        [$from, $into] = [$this->supplier(), $this->supplier()];
        $document = 'F-'.D::sufijo();
        $this->receipt($from, $document);
        $this->receipt($into, $document);
        $route = "/api/v1/compras/proveedores/{$from}/merge/{$into}";

        $preview = $this->ok(200, 'GET', $route, token: $this->purchasing);
        self::assertSame([['document', $document]], array_map(static fn (array $c): array => [$c['kind'], $c['name']], $preview['clashes']));
        self::assertSame([409, 'CATALOG_MERGE_CONFLICT'], $this->detalle('POST', $route, $this->versions($preview), $this->purchasing));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM PUR_GOODS_RECEIPT WHERE GRC_PRV_SUPPLIER = :p', ['p' => $from]));
    }

    public function testMergingModelsKeepsTheFactoryValuesOfTheTarget(): void
    {
        $brand = $this->brand();
        $from = $this->model('Latitude 5420 '.D::sufijo(), $brand, ['MOD_Anio_Lanzamiento' => 2021]);
        $into = $this->model('Latitude 5421 '.D::sufijo(), $brand, ['MOD_Anio_Lanzamiento' => 2022]);
        $this->asset($from);
        [$shared, $own] = [$this->specification(), $this->specification()];
        foreach ([[$from, $shared, '8'], [$into, $shared, '16'], [$from, $own, '3']] as [$model, $specification, $value]) {
            $this->factoryValue($model, $specification, $value);
        }
        $route = "/api/v1/cat/modelos/{$from}/merge/{$into}";

        $preview = $this->ok(200, 'GET', $route, token: $this->admin);
        self::assertSame(['CAT_MODEL_SPECIFICATION.MSP_MOD_MODEL' => 1, 'INV_ACTIVO.MOD_Modelo' => 1], $preview['conteos']);
        self::assertSame([['8', '16']], array_map(static fn (array $v): array => [$v['from'], $v['into']], $preview['discarded']));
        self::assertSame([['key' => 'release_year', 'from' => '2021', 'into' => '2022']], $preview['fields']);

        $this->ok(200, 'POST', $route, [...$this->versions($preview), 'take' => ['release_year']], $this->admin);
        $values = D::conexion()->fetchAllKeyValue('SELECT MSP_TES_SPECIFICATION_TYPE, MSP_DEFAULT_VALUE FROM CAT_MODEL_SPECIFICATION WHERE MSP_MOD_MODEL = :m', ['m' => $into]);
        ksort($values);
        self::assertEquals([$shared => '16', $own => '3'], $values);
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_ACTIVO" WHERE "MOD_Modelo" = :m', ['m' => $into]));
        self::assertSame(2021, $this->releaseYear($into));
        self::assertSame([404, 'MODEL_NOT_FOUND'], $this->detalle('GET', "/api/v1/cat/modelos/{$from}", token: $this->admin));
    }

    public function testOnlyTheSameKindOfModelIsMergedAndOnlyByWhoManagesIt(): void
    {
        $brand = $this->brand();
        $model = $this->model('A '.D::sufijo(), $brand);
        $otherType = $this->model('B '.D::sufijo(), $brand, ['TAC_Tipo_Activo' => I::tipo('COMPUTO')]);
        $otherBrand = $this->model('C '.D::sufijo());
        $twin = $this->model('D '.D::sufijo(), $brand);
        $route = static fn (int $into): string => "/api/v1/cat/modelos/{$model}/merge/{$into}";

        self::assertSame([422, 'MODEL_MERGE_OTHER_TYPE'], $this->detalle('GET', $route($otherType), token: $this->admin));
        self::assertSame([422, 'MODEL_MERGE_OTHER_BRAND'], $this->detalle('GET', $route($otherBrand), token: $this->admin));
        self::assertSame([422, 'CATALOG_MERGE_SAME_ITEM'], $this->detalle('GET', $route($model), token: $this->admin));
        $local = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]));
        self::assertSame([403, 'CATALOG_MERGE_REQUIRES_GLOBAL_SCOPE'], $this->detalle('GET', $route($twin), token: $local));
        self::assertSame(403, $this->pedir('GET', $route($twin), token: $this->purchasing)[0]);
        $technician = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]));
        self::assertSame(403, $this->pedir('GET', "/api/v1/compras/proveedores/{$this->supplier()}/merge/{$this->supplier()}", token: $technician)[0]);
    }

    public function testTheBrandPreviewNamesTwinModelsAndRepeatedSerials(): void
    {
        [$from, $into] = [$this->brand(), $this->brand()];
        $name = 'Opti Plex '.D::sufijo();
        $twin = $this->model($name, $from, ['MOD_Anio_Lanzamiento' => 2020]);
        // A dash instead of a space is the same name for the unique index.
        $kept = $this->model(str_replace(' ', '-', $name), $into);
        $route = "/api/v1/catalogos/marcas/{$from}/fusionar/{$into}";
        $serial = strtoupper('SN-'.D::sufijo());
        [$one, $two] = [$this->asset($twin, ['ACT_Serie_Fabricante' => $serial]), $this->asset($kept, ['ACT_Serie_Fabricante' => $serial])];

        $preview = $this->ok(200, 'GET', $route, token: $this->admin);
        self::assertSame([str_replace(' ', '-', $name)], $preview['gemelos']);
        self::assertSame([['serial', $serial]], array_map(static fn (array $c): array => [$c['kind'], $c['name']], $preview['clashes']));
        self::assertSame([409, 'CATALOG_MERGE_CONFLICT'], $this->detalle('POST', $route, token: $this->admin));

        // Once the serial is corrected, the brands and their twin models become one.
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Serie_Fabricante" = :s WHERE "ACT_Activo" = :a', ['s' => $serial.'-B', 'a' => str_replace('-', '', $one)]);
        self::assertSame(1, $this->ok(200, 'POST', $route, token: $this->admin)['modelos_unidos']);
        foreach ([$one, $two] as $id) {
            self::assertSame($kept, (int) D::conexion()->fetchOne('SELECT "MOD_Modelo" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => str_replace('-', '', $id)]));
        }
        self::assertSame(2020, $this->releaseYear($kept), 'The blank is filled.');
    }

    public function testTheComponentPreviewCountsWhatWouldMove(): void
    {
        $processor = (int) D::conexion()->fetchOne('SELECT "TES_Tipo_Especificacion" FROM "INV_TIPO_ESPECIFICACION" WHERE "TES_Nombre" = \'Procesador\'');
        $create = fn (): array => $this->ok(201, 'POST', '/api/v1/components',
            ['specification_type' => $processor, 'manufacturer' => 'Intel', 'family' => 'Core i7', 'model' => 'i7-'.D::sufijo()], $this->admin);
        [$from, $into] = [$create(), $create()];
        $this->factoryValue($this->model('E '.D::sufijo()), $processor, $from['name']);
        $route = "/api/v1/components/{$from['id']}/merge";

        $preview = $this->ok(200, 'GET', "{$route}/{$into['id']}", token: $this->admin);
        self::assertSame([['CAT_MODEL_SPECIFICATION.MSP_CMP_COMPONENT' => 1], 1], [$preview['conteos'], $preview['total']]);
        self::assertSame(1, $this->ok(200, 'POST', $route, ['into' => $into['id']], $this->admin)['models']);
        self::assertSame([409, 'CATALOG_ITEM_MERGED'], $this->detalle('GET', "{$route}/{$into['id']}", token: $this->admin));
    }

    // ---- Support ----

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, int>
     */
    private function versions(array $preview): array
    {
        return ['from_version' => $preview['from']['version'], 'into_version' => $preview['into']['version']];
    }

    /** @param array<string, string> $data */
    private function supplier(array $data = []): int
    {
        $id = I::proveedor();
        foreach ($data as $column => $value) {
            D::conexion()->executeStatement("UPDATE \"INV_PROVEEDOR\" SET \"{$column}\" = :v WHERE \"PRV_Proveedor\" = :id", ['v' => $value, 'id' => $id]);
        }

        return $id;
    }

    private function brand(): int
    {
        return (int) $this->ok(201, 'POST', '/api/v1/cat/marcas', ['MAR_Nombre' => 'Marca '.D::sufijo()], $this->admin)['MAR_Marca'];
    }

    /** @param array<string, mixed> $data */
    private function model(string $name, ?int $brand = null, array $data = []): int
    {
        return (int) $this->ok(201, 'POST', '/api/v1/cat/modelos', ['MOD_Nombre' => $name, 'MAR_Marca' => $brand ?? $this->brand(), 'TAC_Tipo_Activo' => $this->type, ...$data], $this->admin)['MOD_Modelo'];
    }

    private function releaseYear(int $model): int
    {
        return (int) D::conexion()->fetchOne('SELECT "MOD_Anio_Lanzamiento" FROM "INV_MODELO" WHERE "MOD_Modelo" = :m', ['m' => $model]);
    }

    private function factoryValue(int $model, int $specification, string $value): void
    {
        D::conexion()->executeStatement('INSERT INTO CAT_MODEL_SPECIFICATION (MSP_MOD_MODEL, MSP_TES_SPECIFICATION_TYPE, MSP_DEFAULT_VALUE) VALUES (:m, :s, :v)',
            ['m' => $model, 's' => $specification, 'v' => $value]);
    }

    /** @param array<string, mixed> $data */
    private function asset(int $model, array $data = []): string
    {
        return (string) $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'MG-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $model,
            'TAC_Tipo_Activo' => $this->type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->site, ...$data], $this->admin)['ACT_Activo'];
    }

    private function specification(): int
    {
        return (int) $this->ok(201, 'POST', '/api/v1/cat/tipos-especificacion', ['TES_Nombre' => 'Dato '.D::sufijo()], $this->admin)['TES_Tipo_Especificacion'];
    }

    private function receipt(int $supplier, string $document): void
    {
        $today = (string) $this->ok(200, 'GET', '/api/v1/goods-receipts/form-context', token: $this->purchasing)['received_date'];
        $this->ok(201, 'POST', '/api/v1/goods-receipts', ['supplier_id' => $supplier, 'document_number' => $document, 'received_date' => $today, 'site_id' => $this->site,
            'currency' => 'GTQ', 'purchase_order' => 'OCZQ'.substr($today, 2, 2).\sprintf('%04d', random_int(0, 9999)),
            'lines' => [['item_text' => 'Laptop', 'quantity' => 1, 'unit_cost' => '100.00']]], $this->purchasing);
    }
}

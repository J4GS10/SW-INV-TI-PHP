<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/**
 * The master catalog of components: one entry per component whatever its spelling, assets that point to it,
 * merges that move them and the usage report that counts clean data.
 */
final class ComponentCatalogTest extends PruebaApi
{
    private int $site;
    private int $type;
    private int $model;
    private int $processor;
    private string $admin;
    private string $globalAdmin;
    private string $technician;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Componentes '.D::sufijo());
        $this->type = I::tipo('COMPUTO');
        $this->model = I::modelo($this->type);
        $this->processor = (int) D::conexion()->fetchOne('SELECT "TES_Tipo_Especificacion" FROM "INV_TIPO_ESPECIFICACION" WHERE "TES_Nombre" = \'Procesador\'');
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]));
        $this->globalAdmin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $this->technician = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]));
    }

    public function testTheProcessorIsACatalogWithItsFamiliesPreloaded(): void
    {
        $types = $this->ok(200, 'GET', '/api/v1/components/types', token: $this->technician);
        self::assertContains('Procesador', array_column($types, 'name'));
        $names = array_column($this->ok(200, 'GET', "/api/v1/components?specification_type={$this->processor}", token: $this->technician), 'name');
        self::assertContains('Intel Core i7 (Gen 11)', $names);
        self::assertContains('AMD Ryzen 5 (5000 Series)', $names);
    }

    public function testASecondSpellingOfAComponentIsRefusedNamingTheExistingOne(): void
    {
        $model = 'i7-'.random_int(1000, 9999).'G7';
        $created = $this->ok(201, 'POST', '/api/v1/components', ['specification_type' => $this->processor, 'manufacturer' => 'intel',
            'family' => 'core i7', 'generation' => '11th Gen', 'model' => $model], $this->technician);
        // The maker and family take the spelling the catalog already uses.
        self::assertSame('Intel', $created['manufacturer']);
        self::assertSame('Core i7', $created['family']);
        self::assertSame("Intel Core {$model} (Gen 11)", $created['name']);

        $again = $this->detalle('POST', '/api/v1/components', ['specification_type' => $this->processor, 'manufacturer' => 'Intel(R) Corporation',
            'family' => 'Intel Core i7 processor', 'model' => 'Core '.strtoupper(str_replace('-', ' ', $model))], $this->technician);
        self::assertSame([409, "COMPONENT_ALREADY_EXISTS:{$created['id']}"], $again);

        // Reading roles do not add to the catalog; technicians add but only IT administrators correct or merge.
        $reader = $this->tokenDe(D::crearUsuario(['rol' => 'CONSULTA', 'sedes' => [$this->site]]));
        self::assertSame(403, $this->pedir('POST', '/api/v1/components', ['specification_type' => $this->processor, 'manufacturer' => 'X', 'family' => 'Y'], $reader)[0]);
        self::assertSame(403, $this->pedir('POST', "/api/v1/components/{$created['id']}/merge", ['into' => $created['id']], $this->technician)[0]);
    }

    public function testAnAssetKeepsTheCatalogNameAndOnlyCatalogValuesAreAccepted(): void
    {
        $component = $this->component('Core i5', '12', 'i5-'.random_int(1000, 9999).'U');
        $asset = $this->asset();
        $route = "/api/v1/core/activos/{$asset}/especificaciones";

        self::assertSame([422, 'SPECIFICATION_VALUE_NOT_ALLOWED'], $this->detalle('POST', $route, ['TES_Tipo_Especificacion' => $this->processor, 'ESP_Valor' => 'Un i5 cualquiera'], $this->admin));
        // Typed with other case, spaces or hyphens, the value is stored as the catalog writes it, pointing to it.
        $this->ok(201, 'POST', $route, ['TES_Tipo_Especificacion' => $this->processor, 'ESP_Valor' => strtolower(str_replace('-', ' ', $component['name']))], $this->admin);
        $stored = D::conexion()->fetchAssociative('SELECT e."ESP_Valor", e."ESP_CMP_Component" FROM "INV_ESPECIFICACION" e
            WHERE e."TES_Tipo_Especificacion" = :t AND e."ESP_CMP_Component" = :c', ['t' => $this->processor, 'c' => $component['id']]);
        self::assertSame($component['name'], $stored['ESP_Valor'] ?? null);
    }

    public function testMergingADuplicateMovesItsAssetsAndTheUsageReportCountsThem(): void
    {
        $right = $this->component('Core i9', '13', 'i9-'.random_int(1000, 9999).'H');
        $wrong = $this->component('Core i9', '12', 'i9-'.random_int(1000, 9999).'X');
        foreach ([$right, $wrong] as $component) {
            $this->ok(201, 'POST', "/api/v1/core/activos/{$this->asset()}/especificaciones", ['TES_Tipo_Especificacion' => $this->processor,
                'ESP_Valor' => $component['name']], $this->admin);
        }

        // Merging moves records of every site: an administrator limited to some sites cannot.
        self::assertSame([403, 'CATALOG_MERGE_REQUIRES_GLOBAL_SCOPE'], $this->detalle('POST', "/api/v1/components/{$wrong['id']}/merge", ['into' => $right['id']], $this->admin));
        $merged = $this->ok(200, 'POST', "/api/v1/components/{$wrong['id']}/merge", ['into' => $right['id']], $this->globalAdmin);
        self::assertSame(1, $merged['assets']);
        self::assertSame(2, $merged['component']['assets']);

        $usage = $this->ok(200, 'GET', "/api/v1/components/usage?specification_type={$this->processor}&level=model&site_id={$this->site}", token: $this->admin);
        $row = array_values(array_filter($usage, static fn (array $u): bool => $u['component_id'] === $right['id']));
        self::assertSame(2, $row[0]['assets'] ?? null);
        self::assertSame([], array_values(array_filter($usage, static fn (array $u): bool => $u['component_id'] === $wrong['id'])));
        $family = $this->ok(200, 'GET', "/api/v1/components/usage?specification_type={$this->processor}&level=family&site_id={$this->site}", token: $this->admin);
        self::assertSame([['Intel', 'Core i9', 2]], array_map(static fn (array $u): array => [$u['manufacturer'], $u['family'], $u['assets']], $family));
    }

    /** @return array<string, mixed> */
    private function component(string $family, string $generation, string $model): array
    {
        return $this->ok(201, 'POST', '/api/v1/components', ['specification_type' => $this->processor, 'manufacturer' => 'Intel',
            'family' => $family, 'generation' => $generation, 'model' => $model], $this->technician);
    }

    private function asset(): string
    {
        return $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'CMP-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01',
            'MOD_Modelo' => $this->model, 'TAC_Tipo_Activo' => $this->type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->site], $this->admin)['ACT_Activo'];
    }
}

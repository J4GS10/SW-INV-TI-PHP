<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/** The hostname leaves a trace when the asset is handed over, and two assets can exchange theirs. */
final class HostnameTest extends PruebaApi
{
    private int $site;
    private int $type;
    private int $model;
    private string $admin;
    private string $technician;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        if (0 === D::contar("SELECT COUNT(*) FROM \"INV_TIPO_MOVIMIENTO\" WHERE \"TMO_Nombre\" = 'Asignación'")) {
            D::conexion()->executeStatement("INSERT INTO \"INV_TIPO_MOVIMIENTO\" (\"TMO_Nombre\") VALUES ('Asignación')");
        }
        $this->site = D::crearSede('Hostname '.D::sufijo());
        $this->type = I::tipo('COMPUTO');
        $this->model = I::modelo($this->type);
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]));
        $this->technician = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]));
    }

    public function testHandingOverWithAnotherHostnameReachesTheKardex(): void
    {
        $old = 'OLD-'.D::sufijo();
        $new = 'new-'.D::sufijo();
        $asset = $this->asset($old);
        $taken = 'PC-'.D::sufijo();
        $this->asset($taken);

        self::assertSame([400, 'INVALID_HOSTNAME'], $this->detalle('POST', '/api/v1/trazabilidad/movimientos', $this->handover($asset['ACT_Activo'], 'PC VENTAS'), $this->technician));
        self::assertSame([409, 'HOSTNAME_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/trazabilidad/movimientos', $this->handover($asset['ACT_Activo'], $taken), $this->technician));
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', $this->handover($asset['ACT_Activo'], $new), $this->technician);

        self::assertSame(strtoupper($new), $this->read($asset['ACT_Activo'])['ACT_Hostname']);
        $changes = $this->changes($asset['ACT_Activo']);
        self::assertCount(1, $changes);
        self::assertSame(['antes' => strtoupper($old), 'despues' => strtoupper($new)], $changes[0]['hostname']);
        self::assertTrue(I::cadenaKardexIntegra());
    }

    public function testHandingOverWithTheSameHostnameLeavesNoChange(): void
    {
        $asset = $this->asset('SAME-'.D::sufijo());
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', $this->handover($asset['ACT_Activo'], (string) $asset['ACT_Hostname']), $this->technician);
        self::assertSame([], $this->changes($asset['ACT_Activo']));
    }

    public function testTwoAssetsExchangeTheirHostnames(): void
    {
        $a = $this->asset('A-'.D::sufijo());
        $b = $this->asset('B-'.D::sufijo());

        $result = $this->swap($a, $b, $this->technician);

        self::assertSame([$b['ACT_Hostname'], $a['ACT_Hostname']], [$result['asset']['ACT_Hostname'], $result['other']['ACT_Hostname']]);
        self::assertSame([$b['ACT_Hostname'], $a['ACT_Hostname']], [$this->read($a['ACT_Activo'])['ACT_Hostname'], $this->read($b['ACT_Activo'])['ACT_Hostname']]);
        foreach ([[$a, $b], [$b, $a]] as [$asset, $peer]) {
            $changes = $this->changes($asset['ACT_Activo']);
            self::assertCount(1, $changes);
            self::assertSame(['antes' => $asset['ACT_Hostname'], 'despues' => $peer['ACT_Hostname']], $changes[0]['hostname']);
            self::assertSame($peer['ACT_Codigo_Interno'], $changes[0]['intercambio_con']);
        }
        self::assertTrue(I::cadenaKardexIntegra());
    }

    public function testTheOnlyHostnameMovesToTheOtherAsset(): void
    {
        $a = $this->asset(null);
        $b = $this->asset('ONLY-'.D::sufijo());
        $result = $this->swap($a, $b, $this->admin);
        self::assertSame([$b['ACT_Hostname'], null], [$result['asset']['ACT_Hostname'], $result['other']['ACT_Hostname']]);
        self::assertSame([422, 'HOSTNAME_SWAP_WITHOUT_NAMES'], $this->detalle('PATCH', $this->path($this->asset(null)), ['other_asset_id' => $this->asset(null)['ACT_Activo']], $this->admin));
    }

    public function testTheExchangeIsRefusedOutsideItsRules(): void
    {
        $a = $this->asset('A-'.D::sufijo());
        $b = $this->asset('B-'.D::sufijo());
        $body = ['other_asset_id' => $b['ACT_Activo']];

        self::assertSame([422, 'HOSTNAME_SWAP_SAME_ASSET'], $this->detalle('PATCH', $this->path($a), ['other_asset_id' => $a['ACT_Activo']], $this->admin));
        self::assertSame([412, 'RECORD_CHANGED_BY_ANOTHER_USER'], $this->detalle('PATCH', $this->path($a), [...$body, 'other_row_version' => $b['row_version'] + 1], $this->admin));
        // An asset of a site the technician does not attend is not found.
        $elsewhere = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [D::crearSede('Otra '.D::sufijo())]]));
        self::assertSame([404, 'ASSET_NOT_FOUND'], $this->detalle('PATCH', $this->path($a), $body, $elsewhere));
        self::assertSame(403, $this->detalle('PATCH', $this->path($a), $body, $this->tokenDe(D::crearUsuario(['rol' => 'CONSULTA', 'sedes' => [$this->site]])))[0]);

        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Baja_Fecha" = SYSDATE WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($b['ACT_Activo'])]);
        self::assertSame([409, 'HOSTNAME_SWAP_DECOMMISSIONED'], $this->detalle('PATCH', $this->path($a), $body, $this->admin));
        self::assertSame($a['ACT_Hostname'], $this->read($a['ACT_Activo'])['ACT_Hostname']);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    private function swap(array $a, array $b, string $token): array
    {
        return $this->ok(200, 'PATCH', $this->path($a), ['other_asset_id' => $b['ACT_Activo'], 'other_row_version' => $b['row_version']], $token);
    }

    /** @param array<string, mixed> $asset */
    private function path(array $asset): string
    {
        return "/api/v1/core/activos/{$asset['ACT_Activo']}/hostname/swap";
    }

    /** @return array<string, mixed> */
    private function asset(?string $hostname): array
    {
        return $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'HN-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $this->model,
            'TAC_Tipo_Activo' => $this->type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->site, 'ACT_Hostname' => $hostname], $this->admin);
    }

    /** @return array<string, mixed> */
    private function read(string $asset): array
    {
        return $this->ok(200, 'GET', "/api/v1/core/activos/{$asset}", token: $this->admin);
    }

    /** @return array<string, mixed> */
    private function handover(string $asset, string $hostname): array
    {
        $type = (int) D::conexion()->fetchOne("SELECT MIN(\"TMO_Tipo_Movimiento\") FROM \"INV_TIPO_MOVIMIENTO\" WHERE \"TMO_Nombre\" = 'Asignación'");

        return ['ACT_Activo' => $asset, 'PER_Persona' => Ident::aTexto(D::crearPersona($this->site, 'Ana')), 'ARE_Area' => I::area($this->site),
            'TMO_Tipo_Movimiento' => $type, 'MOV_Motivo' => 'Ingreso', 'ACT_Hostname' => $hostname];
    }

    /** @return list<array<string, mixed>> detail of each CAMBIO_DATOS event of the asset */
    private function changes(string $asset): array
    {
        $rows = D::conexion()->fetchFirstColumn("SELECT DBMS_LOB.SUBSTR(\"KDX_Detalle\", 1000, 1) FROM \"INV_KARDEX\" WHERE \"KDX_Tipo\" = 'CAMBIO_DATOS' AND \"ACT_Activo\" = :a ORDER BY \"KDX_Secuencia\"",
            ['a' => Ident::aHex($asset)]);

        return array_map(static fn (mixed $d): array => json_decode((string) $d, true, flags: \JSON_THROW_ON_ERROR), $rows);
    }
}

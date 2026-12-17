<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/**
 * Mejora 11: umbrales y preferencias con alcance por sede y roles, avisos que llegan solo a quien los
 * pidió (y una sola vez) y el historial de los cartuchos de una impresora.
 */
final class AvisosTest extends PruebaApi
{
    private int $sede;
    private int $otraSede;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->sede = D::crearSede('Avisos '.D::sufijo());
        $this->otraSede = D::crearSede('Avisos otra '.D::sufijo());
        $this->token = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
    }

    public function testQuienFijaCadaUmbralYQuedaEnLaAuditoria(): void
    {
        $tecnico = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->sede]]));
        $adminSede = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->sede]]));

        // El técnico ve y fija solo los umbrales por sede, en sus sedes.
        $lista = $this->ok(200, 'GET', '/api/v1/avisos/umbrales', null, $tecnico);
        self::assertSame(['warranty_days', 'loan_grace_days', 'ticket_stale_days'], array_column($lista['keys'], 'key'));
        $r = $this->ok(200, 'PUT', '/api/v1/avisos/umbrales', ['key' => 'warranty_days', 'site' => $this->sede, 'value' => 30], $tecnico);
        self::assertContains(['key' => 'warranty_days', 'site' => $this->sede, 'subject' => null, 'value' => 30],
            array_map(static fn (array $v): array => array_diff_key($v, ['updated_at' => 1]), $r['values']));
        self::assertSame([403, 'SEDE_OUT_OF_SCOPE'], $this->detalle('PUT', '/api/v1/avisos/umbrales', ['key' => 'warranty_days', 'site' => $this->otraSede, 'value' => 30], $tecnico));
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('PUT', '/api/v1/avisos/umbrales', ['key' => 'warranty_days', 'value' => 30], $tecnico), 'lo global es de TI');
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('PUT', '/api/v1/avisos/umbrales', ['key' => 'license_seats_percent', 'value' => 90], $tecnico));
        // Lo global exige alcance global aun siendo ADMIN_TI.
        self::assertSame([403, 'GLOBAL_SCOPE_REQUIRED'], $this->detalle('PUT', '/api/v1/avisos/umbrales', ['key' => 'model_eos_days', 'value' => 120], $adminSede));
        self::assertSame([400, 'THRESHOLD_OUT_OF_RANGE'], $this->detalle('PUT', '/api/v1/avisos/umbrales', ['key' => 'license_seats_percent', 'value' => 150]));
        self::assertSame([400, 'THRESHOLD_TARGET_INVALID'], $this->detalle('PUT', '/api/v1/avisos/umbrales', ['key' => 'asset_max_age_years', 'value' => 5]), 'la edad va por tipo');
        $tipo = I::tipo();
        $this->ok(200, 'PUT', '/api/v1/avisos/umbrales', ['key' => 'asset_max_age_years', 'subject' => $tipo, 'value' => 5]);
        // Quitarlo vuelve al valor de arriba.
        $sin = $this->ok(200, 'PUT', '/api/v1/avisos/umbrales', ['key' => 'warranty_days', 'site' => $this->sede, 'value' => null], $tecnico);
        self::assertSame([], array_values(array_filter($sin['values'], fn (array $v): bool => 'warranty_days' === $v['key'] && $this->sede === $v['site'])));
        self::assertGreaterThanOrEqual(3, D::contar("SELECT COUNT(*) FROM \"INV_AUDITORIA_SISTEMA\" WHERE \"AUD_Accion\" = 'ALERT_THRESHOLD_CHANGED' "
            ."AND \"AUD_Fecha_Hora\" > SYSTIMESTAMP - INTERVAL '10' MINUTE"));
    }

    public function testCadaPersonaEligeSusAvisosSoloEntreLosQueSuRolVe(): void
    {
        $usuario = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->sede]]);
        $tecnico = $this->tokenDe($usuario);
        $lista = $this->ok(200, 'GET', '/api/v1/me/avisos', null, $tecnico);
        $tipos = array_column($lista, 'kind');
        self::assertContains('ink_low', $tipos);
        self::assertNotContains('depreciation_ending', $tipos, 'el técnico no ve costos');
        $tinta = array_values(array_filter($lista, static fn (array $k): bool => 'ink_low' === $k['kind']))[0];
        self::assertSame([true, true, true, false], [$tinta['enabled'], $tinta['email'], $tinta['in_app'], $tinta['custom']]);

        $r = $this->ok(200, 'PUT', '/api/v1/me/avisos', ['items' => [['kind' => 'ink_low', 'enabled' => true, 'email' => false, 'in_app' => true]]], $tecnico);
        $tinta = array_values(array_filter($r, static fn (array $k): bool => 'ink_low' === $k['kind']))[0];
        self::assertSame([true, false, true, true], [$tinta['enabled'], $tinta['email'], $tinta['in_app'], $tinta['custom']]);
        self::assertSame([400, 'ALERT_KIND_NOT_ALLOWED'], $this->detalle('PUT', '/api/v1/me/avisos',
            ['items' => [['kind' => 'depreciation_ending', 'enabled' => true, 'email' => true, 'in_app' => true]]], $tecnico));
        self::assertSame(1, D::contar("SELECT COUNT(*) FROM \"INV_AUDITORIA_SISTEMA\" WHERE \"AUD_Accion\" = 'ALERT_PREFERENCES_CHANGED' AND \"USU_Usuario\" = :u",
            ['u' => $usuario['id']]));
        // Restablecer vuelve al valor de su rol.
        $r = $this->ok(200, 'PUT', '/api/v1/me/avisos', ['items' => [['kind' => 'ink_low', 'reset' => true]]], $tecnico);
        self::assertFalse(array_values(array_filter($r, static fn (array $k): bool => 'ink_low' === $k['kind']))[0]['custom']);
    }

    public function testElAvisoDeStockLlegaUnaVezYSoloAQuienLoPidioEnSuSede(): void
    {
        $quiere = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->sede]]);
        $noQuiere = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->sede]]);
        $otraSede = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->otraSede]]);
        $tQuiere = $this->tokenDe($quiere);
        $this->ok(200, 'PUT', '/api/v1/me/avisos', ['items' => [['kind' => 'consumable_low', 'enabled' => false, 'email' => false, 'in_app' => false]]], $this->tokenDe($noQuiere));

        // Mínimo como % del objetivo: 25 % de 20 = 5.
        $c = $this->ok(201, 'POST', '/api/v1/consumibles', ['CON_Nombre' => 'Tóner aviso '.D::sufijo(), 'CON_Stock_Actual' => 10, 'SED_Sede' => $this->sede,
            'CON_Stock_Objetivo' => 20, 'CON_Minimo_Porcentaje' => 25]);
        self::assertSame([5, false], [$c['minimo_efectivo'], $c['bajo_stock']]);
        self::assertSame([400, 'CONSUMABLE_TARGET_REQUIRED'], $this->detalle('POST', '/api/v1/consumibles', ['CON_Nombre' => 'Sin objetivo '.D::sufijo(),
            'SED_Sede' => $this->sede, 'CON_Minimo_Porcentaje' => 25]));
        $id = $c['CON_Consumible'];
        $s = $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/salida", ['MOC_Cantidad' => 6, 'MOC_Motivo' => 'Entrega']);
        self::assertSame([4, true, 5], [$s['MOC_Stock_Resultante'], $s['bajo_minimo'], $s['CON_Stock_Minimo']]);
        $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/salida", ['MOC_Cantidad' => 1, 'MOC_Motivo' => 'Uso en taller']);

        $abiertos = fn (): int => D::contar('SELECT COUNT(*) FROM ALR_STATE WHERE STA_KIND = \'consumable_low\' AND STA_SUBJECT = :s AND STA_RESOLVED_AT IS NULL',
            ['s' => "CON:{$id}"]);
        self::assertSame(1, $abiertos(), 'un solo aviso abierto aunque siga bajando');
        $para = fn (array $u): int => D::contar('SELECT COUNT(*) FROM ALR_NOTIFICATION n JOIN ALR_STATE s ON s.STA_STATE = n.NTF_STA_STATE '
            .'WHERE n.NTF_USU_USER = :u AND s.STA_SUBJECT = :s', ['u' => $u['id'], 's' => "CON:{$id}"]);
        self::assertSame([1, 0, 0], [$para($quiere), $para($noQuiere), $para($otraSede)]);

        $campana = $this->ok(200, 'GET', '/api/v1/me/notificaciones', null, $tQuiere);
        self::assertSame(1, $campana['unread']);
        self::assertSame(['consumable_low', 5, '/consumibles', true], [$campana['items'][0]['kind'], $campana['items'][0]['params']['minimum'],
            $campana['items'][0]['link'], $campana['items'][0]['open']]);
        self::assertSame(0, $this->ok(200, 'POST', "/api/v1/me/notificaciones/{$campana['items'][0]['id']}/leida", null, $tQuiere)['unread']);
        // Nadie lee las notificaciones de otro.
        $ajena = $this->ok(200, 'GET', '/api/v1/me/notificaciones', null, $this->tokenDe($otraSede));
        self::assertNotContains($campana['items'][0]['id'], array_column($ajena['items'], 'id'));

        // Reponer cierra el aviso; volver a bajar avisa de nuevo.
        $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/entrada", ['MOC_Cantidad' => 10, 'MOC_Motivo' => 'Compra menor']);
        self::assertSame(0, $abiertos());
        $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/salida", ['MOC_Cantidad' => 10, 'MOC_Motivo' => 'Uso en taller']);
        self::assertSame(2, $para($quiere));

        // El técnico de la sede fija el mínimo; para el de otra sede el consumible no existe (no se revela).
        $this->ok(200, 'PATCH', "/api/v1/consumibles/{$id}/umbrales", ['CON_Stock_Minimo' => 2, 'CON_Minimo_Porcentaje' => null], $tQuiere);
        self::assertSame([404, 'CONSUMABLE_NOT_FOUND'], $this->detalle('PATCH', "/api/v1/consumibles/{$id}/umbrales", ['CON_Stock_Minimo' => 3], $this->tokenDe($otraSede)));
    }

    public function testElCartuchoDejaRegistroDeLoQueRestaLoUsadoYCuandoEntraYSale(): void
    {
        $tipo = I::tipo();
        $modelo = I::modelo($tipo);
        $impresora = $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'SN-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-15',
            'MOD_Modelo' => $modelo, 'TAC_Tipo_Activo' => $tipo, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->sede]);
        $dedicado = $this->ok(201, 'POST', '/api/v1/consumibles', ['CON_Nombre' => 'Cartucho original '.D::sufijo(), 'CON_Stock_Actual' => 5,
            'SED_Sede' => $this->sede, 'CON_Tipo_Cartucho' => 'DEDICADO', 'CON_Aviso_Nivel' => 20]);
        $recargable = $this->ok(201, 'POST', '/api/v1/consumibles', ['CON_Nombre' => 'Cartucho recargable '.D::sufijo(), 'CON_Stock_Actual' => 5,
            'SED_Sede' => $this->sede, 'CON_Tipo_Cartucho' => 'RECARGABLE', 'CON_Aviso_Nivel' => 20]);
        foreach ([$dedicado, $recargable] as $c) {
            $this->ok(200, 'PUT', "/api/v1/consumibles/{$c['CON_Consumible']}/compatibles", ['modelos' => [$modelo]]);
        }
        $equipo = $impresora['ACT_Activo'];

        $s = $this->ok(201, 'POST', "/api/v1/consumibles/{$dedicado['CON_Consumible']}/salida", ['MOC_Cantidad' => 1, 'ACT_Activo' => $equipo]);
        self::assertIsInt($s['cartucho']);
        self::assertSame([400, 'CARTRIDGE_LEVEL_REQUIRED'], $this->detalle('POST', "/api/v1/consumibles/{$recargable['CON_Consumible']}/salida",
            ['MOC_Cantidad' => 1, 'ACT_Activo' => $equipo]), 'el recargable pide su %');
        $r = $this->ok(201, 'POST', "/api/v1/consumibles/{$recargable['CON_Consumible']}/salida", ['MOC_Cantidad' => 1, 'ACT_Activo' => $equipo, 'nivel_cartucho' => 70]);

        $cartuchos = $this->ok(200, 'GET', "/api/v1/cartuchos/activo/{$equipo}");
        self::assertCount(2, $cartuchos['compatible']);
        $niveles = array_column($cartuchos['cartridges'], 'level', 'id');
        self::assertSame([100, 70], [$niveles[$s['cartucho']], $niveles[$r['cartucho']]]);

        $id = $s['cartucho'];
        self::assertSame(50, $this->ok(201, 'POST', "/api/v1/cartuchos/{$id}/lectura", ['nivel' => 50])['level']);
        self::assertSame([422, 'LEVEL_ABOVE_PREVIOUS'], $this->detalle('POST', "/api/v1/cartuchos/{$id}/lectura", ['nivel' => 60]));
        self::assertSame([422, 'CARTRIDGE_NOT_REFILLABLE'], $this->detalle('POST', "/api/v1/cartuchos/{$id}/recarga", ['nivel' => 90]));
        $this->ok(201, 'POST', "/api/v1/cartuchos/{$id}/lectura", ['nivel' => 15]);
        $tinta = fn (int $c): int => D::contar('SELECT COUNT(*) FROM ALR_STATE WHERE STA_SUBJECT = :s AND STA_RESOLVED_AT IS NULL', ['s' => "INK:{$c}"]);
        self::assertSame(1, $tinta($id), 'tinta baja');
        $this->ok(201, 'POST', "/api/v1/cartuchos/{$r['cartucho']}/recarga", ['nivel' => 95]);

        $this->ok(200, 'POST', "/api/v1/cartuchos/{$id}/retiro", ['motivo' => 'AGOTADO']);
        self::assertSame([409, 'CARTRIDGE_ALREADY_REMOVED'], $this->detalle('POST', "/api/v1/cartuchos/{$id}/lectura", ['nivel' => 10]));
        self::assertSame(0, $tinta($id), 'retirado: el aviso se cierra');

        $historial = array_values(array_filter($this->ok(200, 'GET', "/api/v1/cartuchos/activo/{$equipo}")['cartridges'], static fn (array $c): bool => $c['id'] === $id))[0];
        self::assertSame(['INSTALACION', 'LECTURA', 'LECTURA', 'RETIRO'], array_column($historial['readings'], 'kind'));
        self::assertSame(85, $historial['used_total'], 'usado: 50 + 35');
        self::assertSame('AGOTADO', $historial['removal_reason']);
        $kardex = D::conexion()->fetchFirstColumn('SELECT "KDX_Tipo" FROM "INV_KARDEX" WHERE "ACT_Activo" = :a ORDER BY "KDX_Secuencia"', ['a' => str_replace('-', '', $equipo)]);
        self::assertContains('CARTUCHO_RECARGADO', $kardex);
        self::assertContains('CARTUCHO_RETIRADO', $kardex);
        self::assertTrue(I::cadenaKardexIntegra());
    }
}

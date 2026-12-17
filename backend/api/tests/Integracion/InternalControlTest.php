<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Dominio\Reloj;
use App\Security\AuditSeal;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/** Controls found missing in the internal audit of 2026-12: each test is one way around them that no longer works. */
final class InternalControlTest extends PruebaApi
{
    private int $site;
    private int $type;
    private int $model;
    /** @var array<string, mixed> */
    private array $adminUser;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Control '.D::sufijo());
        $this->type = I::tipo('COMPUTO');
        $this->model = I::modelo($this->type);
        $this->adminUser = D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]);
        $this->admin = $this->tokenDe($this->adminUser);
    }

    public function testWhoEditsAReceiptCannotConfirmIt(): void
    {
        $receipt = $this->receipt($this->account('COMPRAS'));
        $url = "/api/v1/goods-receipts/{$receipt['id']}";
        $edited = $this->ok(200, 'PATCH', $url, ['lines' => [['item_text' => 'Laptop', 'quantity' => 1, 'unit_cost' => '100.00']]], $this->admin);
        self::assertSame([403, 'GOODS_RECEIPT_CANNOT_CONFIRM_OWN'], $this->detalle('POST', "{$url}/confirm", $this->classified($edited, 1), $this->admin));

        $audit = $this->lastAudit('UPDATE', 'PUR_GOODS_RECEIPT');
        self::assertSame([2, 1], [$audit['lines_before'][0]['quantity'], $audit['lines_after'][0]['quantity']]);
    }

    public function testWhoRegisteredAReceiptCannotApproveItsDifference(): void
    {
        $owner = D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]);
        $token = $this->tokenDe($owner);
        $receipt = $this->receipt($token);
        $url = "/api/v1/goods-receipts/{$receipt['id']}";
        $body = [...$this->classified($receipt, 1), 'difference_reason' => 'Llegó una menos'];
        $approval = $this->ok(202, 'POST', "{$url}/confirm", $body, $this->admin)['approval_id'];

        foreach (['aprobar', 'rechazar'] as $action) {
            self::assertSame([403, 'CANNOT_APPROVE_OWN_RECEIPT'], $this->detalle('POST', "/api/v1/aprobaciones/{$approval}/{$action}", ['comentario' => 'De acuerdo'], $token));
        }
        $listed = array_column($this->ok(200, 'GET', '/api/v1/aprobaciones?estado=PENDIENTE', token: $token), null, 'APR_Aprobacion')[$approval];
        self::assertSame([true, false], [$listed['own_receipt'], $listed['es_mia']]);
        self::assertNotContains($approval, $this->pendingApprovals($token), 'It is not a pending task of who cannot resolve it.');
        self::assertNotContains($approval, $this->pendingApprovals($this->admin));
        $third = $this->account('ADMIN_TI');
        self::assertContains($approval, $this->pendingApprovals($third));

        // The way out without a third person: who confirmed withdraws the request and counts again.
        $this->ok(200, 'POST', "/api/v1/aprobaciones/{$approval}/anular", [], $this->admin);
        $again = $this->ok(200, 'GET', $url, token: $this->admin);
        self::assertSame(['REGISTERED', 'DIFFERENCE_WITHDRAWN'], [$again['status'], array_column($again['events'], 'event')[2]]);
        $second = $this->ok(202, 'POST', "{$url}/confirm", $body, $this->admin)['approval_id'];
        $this->ok(200, 'POST', "/api/v1/aprobaciones/{$second}/aprobar", ['comentario' => 'Contado'], $third);
        self::assertSame('CONFIRMED', $this->ok(200, 'GET', $url, token: $this->admin)['status']);
    }

    public function testATechnicianWithdrawsTheirOwnRequestButNotSomebodyElses(): void
    {
        $receipt = $this->receipt($this->account('COMPRAS'));
        $technician = $this->account('TECNICO');
        $url = "/api/v1/goods-receipts/{$receipt['id']}";
        $approval = $this->ok(202, 'POST', "/api/v1/goods-receipts/{$receipt['id']}/confirm", [...$this->classified($receipt, 1), 'difference_reason' => 'Llegó una menos'], $technician)['approval_id'];
        self::assertTrue($this->ok(200, 'GET', $url, token: $technician)['difference_mine'], 'The screen offers them to withdraw it.');
        self::assertFalse($this->ok(200, 'GET', $url, token: $this->admin)['difference_mine']);
        self::assertContains($this->pedir('POST', "/api/v1/aprobaciones/{$approval}/anular", [], $this->account('TECNICO'))[0], [403, 404]);
        self::assertSame(403, $this->pedir('GET', '/api/v1/aprobaciones', token: $technician)[0], 'Withdrawing their own does not open the list to them.');
        self::assertSame(403, $this->pedir('POST', "/api/v1/aprobaciones/{$approval}/aprobar", [], $technician)[0]);
        self::assertSame('ANULADA', $this->ok(200, 'POST', "/api/v1/aprobaciones/{$approval}/anular", [], $technician)['APR_Estado']);
    }

    public function testTheOpeningBalanceIsTheClosingOneAndWhatChangedLaterIsShownApart(): void
    {
        $this->asset(['ACT_Fecha_Compra' => '2026-02-10', 'ACT_Costo' => '100.00', 'ACT_Moneda' => 'GTQ']);
        $this->ok(201, 'POST', "/api/v1/inventario/cierre-mensual/cerrar?anio=2026&mes=2&sede_id={$this->site}", [], $this->admin);
        // A receipt of February confirmed once the month was closed.
        $late = $this->asset(['ACT_Fecha_Compra' => '2026-03-02', 'ACT_Costo' => '40.00', 'ACT_Moneda' => 'GTQ']);
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Fecha_Compra" = DATE \'2026-02-20\' WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($late)]);
        $this->asset(['ACT_Fecha_Compra' => '2026-03-05', 'ACT_Costo' => '7.00', 'ACT_Moneda' => 'GTQ']);

        $march = $this->ok(200, 'GET', "/api/v1/inventario/cierre-mensual?anio=2026&mes=3&sede_id={$this->site}", token: $this->admin);
        self::assertSame('2026-02', $march['periodo_enlazado']);
        $row = $march['activos'][0];
        self::assertSame([1, '100.00', 1, '40.00', 1, '7.00', 0, 3, '147.00'], [$row['inicial_cantidad'], $row['inicial_valor'], $row['ajuste_cantidad'], $row['ajuste_valor'],
            $row['altas_cantidad'], $row['altas_valor'], $row['bajas_cantidad'], $row['final_cantidad'], $row['final_valor']]);
        self::assertNull($this->ok(200, 'GET', "/api/v1/inventario/cierre-mensual?anio=2026&mes=2&sede_id={$this->site}", token: $this->admin)['periodo_enlazado']);
    }

    public function testAMonthClosedForEverySiteIsClosedForEachOne(): void
    {
        $this->asset(['ACT_Fecha_Compra' => '2025-05-10', 'ACT_Costo' => '100.00', 'ACT_Moneda' => 'GTQ']);
        $other = D::crearSede('Otra '.D::sufijo());
        $global = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $url = '/api/v1/inventario/cierre-mensual';
        $this->ok(201, 'POST', "{$url}/cerrar?anio=2025&mes=5", [], $global);

        // Who works in one site does not see that closing in the table, and must not close it again.
        self::assertSame([409, 'MONTH_CLOSED_FOR_ALL_SITES'], $this->detalle('POST', "{$url}/cerrar?anio=2025&mes=5&sede_id={$this->site}", [], $this->admin));
        $may = $this->ok(200, 'GET', "{$url}?anio=2025&mes=5&sede_id={$this->site}", token: $this->admin);
        self::assertSame([true, true, [$this->site]], [$may['frozen'], $may['all_sites_close'], array_values(array_unique(array_column($may['activos'], 'SED_Sede')))]);
        self::assertSame([], $this->ok(200, 'GET', "{$url}?anio=2025&mes=5&sede_id={$other}", token: $global)['activos']);

        $june = $this->ok(200, 'GET', "{$url}?anio=2025&mes=6&sede_id={$this->site}", token: $this->admin);
        self::assertSame(['2025-05', 1, '100.00', 0], [$june['periodo_enlazado'], $june['activos'][0]['inicial_cantidad'], $june['activos'][0]['inicial_valor'], $june['activos'][0]['ajuste_cantidad']]);
        self::assertSame(200, $this->pedir('GET', "{$url}.xlsx?anio=2025&mes=5&sede_id={$this->site}", token: $this->admin)[0]);
    }

    public function testTheActHidesCostsFromWhoDoesNotSeeThem(): void
    {
        $receipt = $this->receipt($this->account('COMPRAS'));
        $this->ok(200, 'POST', "/api/v1/goods-receipts/{$receipt['id']}/confirm", $this->classified($receipt, 2), $this->admin);
        $act = self::getContainer()->get(\App\GoodsReceipt\Application\GoodsReceiptAct::class);
        \assert($act instanceof \App\GoodsReceipt\Application\GoodsReceiptAct);
        self::assertStringContainsString('100.00', $act->html((int) $receipt['id'], \App\Documentos\Idioma::Es, true));
        self::assertStringNotContainsString('100.00', $act->html((int) $receipt['id'], \App\Documentos\Idioma::Es, false));
    }

    public function testAnExtraZeroDoesNotCreateAssetsByTheMillion(): void
    {
        $receipt = $this->receipt($this->account('COMPRAS'));
        self::assertSame([400, 'GOODS_RECEIPT_INVALID_QUANTITY'], $this->detalle('PATCH', "/api/v1/goods-receipts/{$receipt['id']}",
            ['lines' => [['item_text' => 'Laptop', 'quantity' => 99_999_999, 'unit_cost' => '1.00']]], $this->admin));
        self::assertSame(422, $this->pedir('POST', '/api/v1/consumibles', ['CON_Nombre' => 'Cable '.D::sufijo(), 'SED_Sede' => $this->site, 'CON_Stock_Actual' => 999_999_999], $this->admin)[0]);
    }

    public function testARepairIsNotClosedWithADateOfAClosedMonth(): void
    {
        $asset = $this->asset();
        $type = (int) D::conexion()->fetchOne('SELECT MIN("TMA_Tipo_Mantenimiento") FROM "INV_TIPO_MANTENIMIENTO"');
        if (0 === $type) {
            D::conexion()->executeStatement("INSERT INTO \"INV_TIPO_MANTENIMIENTO\" (\"TMA_Nombre\") VALUES ('Correctivo')");
            $type = (int) D::conexion()->fetchOne('SELECT MIN("TMA_Tipo_Mantenimiento") FROM "INV_TIPO_MANTENIMIENTO"');
        }
        $ticket = $this->ok(201, 'POST', '/api/v1/mantenimiento/', ['ACT_Activo' => $asset, 'TMA_Tipo_Mantenimiento' => $type, 'MAN_Descripcion_Falla' => 'No enciende',
            'PER_Persona_Solicita' => Ident::aTexto(D::crearPersona($this->site))], $this->admin)['MAN_Mantenimiento'];
        D::conexion()->executeStatement('UPDATE "INV_MANTENIMIENTO" SET "MAN_Fecha_Ingreso" = TIMESTAMP \'2026-02-01 12:00:00\' WHERE "MAN_Mantenimiento" = :m', ['m' => Ident::aHex($ticket)]);
        $this->ok(201, 'POST', "/api/v1/inventario/cierre-mensual/cerrar?anio=2026&mes=2&sede_id={$this->site}", [], $this->admin);
        self::assertSame([400, 'DATE_IN_CLOSED_MONTH:2026-02'], $this->detalle('PATCH', "/api/v1/mantenimiento/{$ticket}/cerrar", ['MAN_Costo_Total' => 5, 'MAN_Fecha_Cierre' => '2026-02-15T12:00:00'], $this->admin));
        $this->ok(200, 'PATCH', "/api/v1/mantenimiento/{$ticket}/cerrar", ['MAN_Costo_Total' => 5, 'MAN_Fecha_Cierre' => '2026-03-15T12:00:00'], $this->admin);
    }

    public function testReopeningAMonthTellsTheAuditorAndTheOtherITAdministrators(): void
    {
        $auditor = D::crearUsuario(['rol' => 'AUDITOR', 'sedes' => [$this->site]]);
        $other = D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]);
        $outsider = D::crearUsuario(['rol' => 'AUDITOR', 'sedes' => [D::crearSede('Ajena '.D::sufijo())]]);
        $this->ok(201, 'POST', "/api/v1/inventario/cierre-mensual/cerrar?anio=2026&mes=4&sede_id={$this->site}", [], $this->admin);
        $this->ok(200, 'POST', '/api/v1/inventario/cierre-mensual/reabrir', ['anio' => 2026, 'mes' => 4, 'sede_id' => $this->site, 'motivo' => 'Faltaba una factura de abril'], $this->admin);
        $recipients = mb_strtolower((string) D::conexion()->fetchOne("SELECT \"EOB_Para\" FROM \"SYS_EMAIL_OUTBOX\" WHERE \"EOB_Plantilla\" = 'mes_reabierto' ORDER BY \"EOB_Proximo_Intento\" DESC FETCH FIRST 1 ROWS ONLY"));
        self::assertStringContainsString(mb_strtolower((string) $auditor['correo']), $recipients);
        self::assertStringContainsString(mb_strtolower((string) $other['correo']), $recipients);
        self::assertStringNotContainsString(mb_strtolower((string) $outsider['correo']), $recipients);
        self::assertStringNotContainsString(mb_strtolower((string) $this->adminUser['correo']), $recipients);
    }

    public function testAChangeKeepsWhatTheRecordSaidBeforeButNeverAnAmount(): void
    {
        $asset = $this->asset(['ACT_Costo' => '100.00', 'ACT_Moneda' => 'GTQ', 'ACT_Factura' => 'F-1']);
        $this->ok(200, 'PATCH', "/api/v1/core/activos/{$asset}", ['ACT_Factura' => 'F-2', 'ACT_Costo' => '250.00'], $this->admin);
        $diff = $this->lastAudit('UPDATE', 'INV_ACTIVO')['diff'];
        self::assertSame(['antes' => 'F-1', 'despues' => 'F-2'], $diff['ACT_Factura']);
        self::assertStringNotContainsString('250', (string) json_encode($diff));

        $provider = I::proveedor();
        $before = (string) D::conexion()->fetchOne('SELECT "PRV_Nombre" FROM "INV_PROVEEDOR" WHERE "PRV_Proveedor" = :p', ['p' => $provider]);
        $this->ok(200, 'PATCH', "/api/v1/compras/proveedores/{$provider}", ['PRV_Nombre' => $name = 'Renombrado '.D::sufijo()], $this->admin);
        self::assertSame(['antes' => $before, 'despues' => $name], $this->lastAudit('UPDATE', 'INV_PROVEEDOR')['diff']['PRV_Nombre']);
    }

    public function testASiteAssignedToAccountsSaysWhyItCannotBeDeleted(): void
    {
        $global = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        self::assertSame([409, 'CANNOT_DELETE_SITE_ASSIGNED_TO_ACCOUNTS'], $this->detalle('DELETE', "/api/v1/geo/sedes/{$this->site}", token: $global));
        $empty = D::crearSede('Por error '.D::sufijo());
        self::assertSame(204, $this->pedir('DELETE', "/api/v1/geo/sedes/{$empty}", token: $global)[0]);
    }

    public function testAMissingItemIsNotPlacedInAnotherSite(): void
    {
        $other = D::crearSede('Destino '.D::sufijo());
        $both = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site, $other]]));
        $asset = $this->asset();
        $count = $this->ok(201, 'POST', '/api/v1/inventario/tomas', ['SED_Sede' => $this->site], $both)['TOM_Toma'];
        $this->ok(200, 'POST', "/api/v1/inventario/tomas/{$count}/cerrar", token: $both);
        $missing = array_column($this->ok(200, 'GET', '/api/v1/inventario/faltantes?abiertos=true', token: $both), null, 'ACT_Activo')[$asset];
        self::assertSame($this->site, $missing['SED_Sede']);
        $url = "/api/v1/inventario/faltantes/{$missing['FAL_Faltante']}/localizado";
        self::assertSame([409, 'MISSING_ITEM_FOUND_IN_ANOTHER_SITE'], $this->detalle('POST', $url, ['nota' => 'Apareció', 'ARE_Area' => I::area($other)], $both));
        $this->ok(200, 'POST', $url, ['nota' => 'Apareció', 'ARE_Area' => I::area($this->site)], $both);
    }

    public function testManualStockMovementsNeedAReasonAndShowUpInTheMonth(): void
    {
        $unit = (int) D::conexion()->fetchOne('SELECT COUNT(*) FROM "INV_CONSUMIBLE"');
        $id = $this->ok(201, 'POST', '/api/v1/consumibles', ['CON_Nombre' => 'Cable '.D::sufijo().$unit, 'CON_Unidad' => 'unidad', 'SED_Sede' => $this->site], $this->admin)['CON_Consumible'];
        self::assertSame([422, 'STOCK_IN_NEEDS_REASON'], $this->detalle('POST', "/api/v1/consumibles/{$id}/entrada", ['MOC_Cantidad' => 3], $this->admin));
        $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/entrada", ['MOC_Cantidad' => 3, 'MOC_Motivo' => 'Hallazgo en bodega'], $this->admin);
        $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/salida", ['MOC_Cantidad' => 1, 'MOC_Motivo' => 'Se dañó'], $this->admin);
        $this->ok(201, 'POST', "/api/v1/consumibles/{$id}/salida", ['MOC_Cantidad' => 1, 'PER_Persona' => Ident::aTexto(D::crearPersona($this->site))], $this->admin);
        $now = Reloj::ahora()->setTimezone(new \DateTimeZone('America/Guatemala'));
        $month = $this->ok(200, 'GET', "/api/v1/inventario/cierre-mensual?anio={$now->format('Y')}&mes={$now->format('n')}&sede_id={$this->site}", token: $this->admin);
        self::assertSame([['ENTRADA', 3, 'Hallazgo en bodega'], ['SALIDA', 1, 'Se dañó']], array_map(static fn (array $m): array => [$m['tipo'], $m['cantidad'], $m['motivo']], $month['manuales']));
    }

    public function testACountStuckWhileClosingOpensAgain(): void
    {
        $count = $this->ok(201, 'POST', '/api/v1/inventario/tomas', ['SED_Sede' => $this->site], $this->admin)['TOM_Toma'];
        $url = "/api/v1/inventario/tomas/{$count}";
        self::assertSame([409, 'INVENTORY_COUNT_NOT_CLOSING'], $this->detalle('POST', "{$url}/reabrir", token: $this->admin));
        D::conexion()->executeStatement("UPDATE \"INV_TOMA_INVENTARIO\" SET \"TOM_Estado\" = 'CERRANDO' WHERE \"TOM_Toma\" = :t", ['t' => $count]);
        self::assertSame(403, $this->pedir('POST', "{$url}/reabrir", token: $this->account('TECNICO'))[0]);
        self::assertSame('ABIERTA', $this->ok(200, 'POST', "{$url}/reabrir", token: $this->admin)['TOM_Estado']);
        self::assertSame('ANULADA', $this->ok(200, 'POST', "{$url}/anular", token: $this->admin)['TOM_Estado']);
    }

    public function testAStoreroomWithEquipmentKeepsItsType(): void
    {
        $asset = $this->asset();
        $area = (int) D::conexion()->fetchOne('SELECT "ARE_Area_Ubicacion" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($asset)]);
        D::conexion()->executeStatement('INSERT INTO "INV_TIPO_AREA" ("TAR_Nombre") VALUES (:n)', ['n' => $name = 'Oficina '.D::sufijo()]);
        $other = (int) D::conexion()->fetchOne('SELECT "TAR_Tipo_Area" FROM "INV_TIPO_AREA" WHERE "TAR_Nombre" = :n', ['n' => $name]);
        self::assertGreaterThan(0, $other);
        self::assertSame([409, 'WAREHOUSE_AREA_HAS_ASSETS'], $this->detalle('PATCH', "/api/v1/geo/areas/{$area}", ['TAR_Tipo_Area' => $other], $this->admin));
        $this->ok(200, 'PATCH', "/api/v1/geo/areas/{$area}", ['ARE_Nombre' => 'Bodega norte '.D::sufijo()], $this->admin);
    }

    public function testTheNamesTheSystemLooksForCannotBeChanged(): void
    {
        $type = I::movementType('Asignación');
        $global = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        self::assertSame([409, 'SYSTEM_RECORD_CANNOT_BE_RENAMED'], $this->detalle('PATCH', "/api/v1/trazabilidad/tipos/{$type}", ['TMO_Nombre' => 'Entrega '.D::sufijo()], $global));
        self::assertSame([409, 'CANNOT_MODIFY_SYSTEM_OPERATIONAL_STATUS'], $this->detalle('PATCH', '/api/v1/cat/estados-operativos/'.I::estado('Instalado'), ['EOP_Nombre' => 'Puesto'], $global));
    }

    public function testLeavingTheSystemWithoutITAdministratorsNeedsToBeConfirmed(): void
    {
        $c = D::conexion();
        $others = $c->fetchFirstColumn("SELECT \"USU_Usuario\" FROM \"INV_USUARIO\" WHERE \"USU_Rol\" = 'ADMIN_TI' AND \"USU_Estado\" = 1 AND \"USU_Usuario\" <> :u", ['u' => $this->adminUser['id']]);
        $super = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        $url = '/api/v1/org/usuarios/'.Ident::aTexto((string) $this->adminUser['id']);
        try {
            $c->executeStatement("UPDATE \"INV_USUARIO\" SET \"USU_Estado\" = 0 WHERE \"USU_Rol\" = 'ADMIN_TI' AND \"USU_Usuario\" <> :u", ['u' => $this->adminUser['id']]);
            self::assertSame([409, 'LAST_IT_ADMIN_NEEDS_CONFIRMATION'], $this->detalle('DELETE', $url, token: $super));
            self::assertSame([409, 'LAST_IT_ADMIN_NEEDS_CONFIRMATION'], $this->detalle('PATCH', $url, ['USU_Rol' => 'CONSULTA'], $super));
            self::assertSame([409, 'LAST_IT_ADMIN_NEEDS_CONFIRMATION'], $this->detalle('POST', "{$url}/lock", ['reason' => 'Vacaciones largas'], $super));
            // Inactivity never disables the last one, whatever its age.
            $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Ultimo_Login" = :f WHERE "USU_Usuario" = :u', ['f' => Reloj::aBd(Reloj::ahora()->modify('-400 days')), 'u' => $this->adminUser['id']]);
            self::assertNotContains($this->adminUser['username'], self::servicio(\App\Tareas\MantenimientoSeguridad::class)->desactivarInactivas());
            self::assertSame(204, $this->pedir('DELETE', "{$url}?confirm=true", token: $super)[0]);
        } finally {
            foreach ($others as $id) {
                $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Estado" = 1 WHERE "USU_Usuario" = :u', ['u' => $id]);
            }
        }
    }

    public function testWhoeverStoppedSigningInIsToldOnceBeforeLosingTheAccount(): void
    {
        $user = D::crearUsuario(['rol' => 'CONSULTA', 'sedes' => [$this->site]]);
        D::conexion()->executeStatement('UPDATE "INV_USUARIO" SET "USU_Ultimo_Login" = :f WHERE "USU_Usuario" = :u', ['f' => Reloj::aBd(Reloj::ahora()->modify('-85 days')), 'u' => $user['id']]);
        $notices = static fn (): int => D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'ACCOUNT_INACTIVITY_NOTICE\' AND "AUD_Snapshot_JSON" LIKE :u', ['u' => "%{$user['username']}%"]);
        $maintenance = self::servicio(\App\Tareas\MantenimientoSeguridad::class);
        $maintenance->ejecutar();
        $maintenance->ejecutar();
        self::assertSame(1, $notices());
        self::assertSame(1, D::contar('SELECT "USU_Estado" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $user['id']]));
    }

    public function testTheAuditSealGivesAwayAnyChangeInTheDatabase(): void
    {
        $c = D::conexion();
        // Whoever owns the schema can switch the trigger off; the signature gives them away anyway.
        $tamper = static function (string $sql, array $params = []) use ($c): void {
            $c->executeStatement('ALTER TRIGGER TRG_AUDIT_SEAL_APPEND_ONLY DISABLE');
            try {
                $c->executeStatement($sql, $params);
            } finally {
                $c->executeStatement('ALTER TRIGGER TRG_AUDIT_SEAL_APPEND_ONLY ENABLE');
            }
        };
        $tamper('DELETE FROM SEC_AUDIT_SEAL');
        $seal = self::servicio(AuditSeal::class);
        $future = Reloj::ahora()->modify('+2 hours');
        while ($seal->seal($future) > 0) {
            continue;
        }
        self::assertSame([], $seal->verify(null)['broken']);

        $last = (int) $c->fetchOne('SELECT MAX(ASL_SEAL) FROM SEC_AUDIT_SEAL');
        self::assertGreaterThan(0, $last);
        foreach (['UPDATE SEC_AUDIT_SEAL SET ASL_EVENTS = 0', 'DELETE FROM SEC_AUDIT_SEAL'] as $attack) {
            try {
                $c->executeStatement($attack);
                self::fail('The database lets a seal be changed.');
            } catch (\Doctrine\DBAL\Exception $e) {
                self::assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $tamper('UPDATE SEC_AUDIT_SEAL SET ASL_EVENTS = ASL_EVENTS - 1 WHERE ASL_SEAL = :n', ['n' => $last]);
        self::assertSame([$last], $seal->verify(null)['broken'], 'Whoever changes the seal cannot sign it.');
        self::assertSame(1, (new \App\Repositorio\OperationsOracle($c))->brokenAuditSeals());
        $tamper('UPDATE SEC_AUDIT_SEAL SET ASL_EVENTS = ASL_EVENTS + 1 WHERE ASL_SEAL = :n', ['n' => $last]);

        // An event slipped into an interval already sealed.
        $c->executeStatement('INSERT INTO "INV_AUDITORIA_SISTEMA" ("AUD_Auditoria", "AUD_Fecha_Hora", "AUD_Accion", "AUD_Entidad_Afectada") '
            .'SELECT :id, ASL_TO, \'FALSO\', \'PRUEBA\' FROM SEC_AUDIT_SEAL WHERE ASL_SEAL = :n', ['id' => Ident::nuevo(), 'n' => $last]);
        self::assertSame([$last], $seal->verify(null)['broken']);
        $tamper('DELETE FROM SEC_AUDIT_SEAL');
    }

    public function testAdministrationAccountsAreNotListedAsEmployees(): void
    {
        $internal = 'cuenta.'.D::sufijo().'@interna.invalid';
        $person = D::crearPersona($this->site);
        D::conexion()->executeStatement('UPDATE "INV_PERSONA" SET "PER_Email_Corporativo" = :e WHERE "PER_Persona" = :p', ['e' => $internal, 'p' => $person]);
        self::assertNotContains($internal, array_column($this->ok(200, 'GET', '/api/v1/org/personas', token: $this->admin), 'PER_Email_Corporativo'));
        $super = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        self::assertContains($internal, array_column($this->ok(200, 'GET', '/api/v1/org/personas', token: $super), 'PER_Email_Corporativo'));
    }

    private function account(string $role): string
    {
        return $this->tokenDe(D::crearUsuario(['rol' => $role, 'sedes' => [$this->site]]));
    }

    /** @return array<string, mixed> */
    private function receipt(string $token): array
    {
        $today = (new \DateTimeImmutable('now', new \DateTimeZone('America/Guatemala')))->format('Y-m-d');

        return $this->ok(201, 'POST', '/api/v1/goods-receipts', ['supplier_id' => I::proveedor(), 'document_number' => 'F-'.D::sufijo(), 'received_date' => $today, 'site_id' => $this->site, 'currency' => 'GTQ',
            'purchase_order' => 'OCZQ'.substr($today, 2, 2).\sprintf('%04d', random_int(0, 9999)), 'lines' => [['item_text' => 'Laptop', 'quantity' => 2, 'unit_cost' => '100.00']]], $token);
    }

    /**
     * @param array<string, mixed> $receipt
     *
     * @return array<string, mixed>
     */
    private function classified(array $receipt, int $received): array
    {
        return ['lines' => [['id' => $receipt['lines'][0]['id'], 'received_quantity' => $received, 'line_type' => 'ASSET', 'asset_type_id' => $this->type, 'model_id' => $this->model]]];
    }

    /** @param array<string, mixed> $extra */
    private function asset(array $extra = []): string
    {
        return $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'IC-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $this->model,
            'TAC_Tipo_Activo' => $this->type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->site, ...$extra], $this->admin)['ACT_Activo'];
    }

    /** @return list<int> */
    private function pendingApprovals(string $token): array
    {
        $items = array_column($this->ok(200, 'GET', '/api/v1/inventario/atencion', token: $token)['items'], 'items', 'clave');

        return array_column($items['APROBACION_PENDIENTE'] ?? [], 'id');
    }

    /** @return array<string, mixed> */
    private function lastAudit(string $action, string $table): array
    {
        return (array) json_decode((string) D::conexion()->fetchOne('SELECT "AUD_Snapshot_JSON" FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = :a AND "AUD_Entidad_Afectada" = :t '
            .'ORDER BY "AUD_Fecha_Hora" DESC FETCH FIRST 1 ROWS ONLY', ['a' => $action, 't' => $table]), true);
    }
}

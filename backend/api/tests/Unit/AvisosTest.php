<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Alerts\Domain\AlertKind;
use App\Alerts\Domain\CartridgeRules;
use App\Alerts\Domain\Recipient;
use App\Alerts\Domain\StockRules;
use App\Alerts\Domain\ThresholdKey;
use App\Alerts\Domain\Thresholds;
use App\Dominio\ErrorDominio;
use App\Notificaciones\EventoNotificacion;
use PHPUnit\Framework\TestCase;

/** Mejora 11: reglas puras de mínimos, umbrales, cartuchos y destinatarios de los avisos. */
final class AvisosTest extends TestCase
{
    public function testElMinimoEsFijoOUnPorcentajeDelObjetivoRedondeadoHaciaArriba(): void
    {
        self::assertSame(5, StockRules::effectiveMinimum(5, null, null));
        self::assertSame(3, StockRules::effectiveMinimum(5, 10, 25), 'el % del objetivo manda sobre el fijo');
        self::assertSame(5, StockRules::effectiveMinimum(5, null, 25), 'sin objetivo no hay %');
        self::assertSame(0, StockRules::effectiveMinimum(-2, null, null));
    }

    public function testBajoMinimoSoloSiSeVigila(): void
    {
        self::assertTrue(StockRules::isLow(3, 3));
        self::assertFalse(StockRules::isLow(4, 3));
        self::assertFalse(StockRules::isLow(0, 0), 'mínimo 0: no se vigila');
    }

    public function testElAvisoSoloSaleAlCruzarElUmbral(): void
    {
        self::assertTrue(StockRules::crossedDown(4, 3, 3));
        self::assertFalse(StockRules::crossedDown(3, 2, 3), 'ya estaba bajo: no se repite');
        self::assertFalse(StockRules::crossedDown(5, 4, 3));
        self::assertFalse(StockRules::crossedDown(5, 0, 0));
    }

    public function testLicenciasYTinta(): void
    {
        self::assertTrue(StockRules::seatsExhausted(8, 10, 80));
        self::assertFalse(StockRules::seatsExhausted(7, 10, 80));
        self::assertFalse(StockRules::seatsExhausted(0, 0, 80));
        self::assertTrue(StockRules::inkLow(15, 15));
        self::assertFalse(StockRules::inkLow(16, 15));
        self::assertFalse(StockRules::inkLow(5, null), 'sin % de aviso no se vigila');
    }

    public function testCartuchoDedicadoArrancaLlenoYElRecargableConSuNivel(): void
    {
        self::assertSame(100, CartridgeRules::installLevel(CartridgeRules::DEDICATED, 40));
        self::assertSame(70, CartridgeRules::installLevel(CartridgeRules::REFILLABLE, 70));
        self::assertNull(CartridgeRules::installLevel(CartridgeRules::REFILLABLE, null));
        self::assertSame(100, CartridgeRules::installLevel(CartridgeRules::REFILLABLE, 140));
    }

    public function testUnaLecturaSoloBajaYUnaRecargaSoloSubeEnElRecargable(): void
    {
        self::assertSame(30, CartridgeRules::used(80, 50));
        self::assertSame(90, CartridgeRules::refill(CartridgeRules::REFILLABLE, 20, 90));
        foreach ([
            'LEVEL_ABOVE_PREVIOUS' => static fn () => CartridgeRules::used(50, 60),
            'CARTRIDGE_NOT_REFILLABLE' => static fn () => CartridgeRules::refill(CartridgeRules::DEDICATED, 20, 90),
            'REFILL_BELOW_CURRENT' => static fn () => CartridgeRules::refill(CartridgeRules::REFILLABLE, 50, 40),
        ] as $codigo => $accion) {
            try {
                $accion();
                self::fail("Se esperaba {$codigo}");
            } catch (ErrorDominio $e) {
                self::assertSame($codigo, $e->getMessage());
            }
        }
    }

    public function testElUmbralMasEspecificoGana(): void
    {
        $t = new Thresholds([
            ['key' => 'warranty_days', 'site' => null, 'subject' => null, 'value' => 60],
            ['key' => 'warranty_days', 'site' => 3, 'subject' => null, 'value' => 30],
            ['key' => 'license_seats_percent', 'site' => null, 'subject' => 9, 'value' => 95],
            ['key' => 'asset_max_age_years', 'site' => null, 'subject' => 4, 'value' => 5],
        ]);
        self::assertSame(30, $t->value(ThresholdKey::WARRANTY_DAYS, 3));
        self::assertSame(60, $t->value(ThresholdKey::WARRANTY_DAYS, 7));
        self::assertSame(60, $t->max(ThresholdKey::WARRANTY_DAYS));
        self::assertSame(95, $t->value(ThresholdKey::LICENSE_SEATS_PERCENT, null, 9));
        self::assertSame(80, $t->value(ThresholdKey::LICENSE_SEATS_PERCENT, null, 1), 'por defecto 80 %');
        self::assertSame(15, $t->value(ThresholdKey::TICKET_STALE_DAYS), 'sin fila: el valor por defecto');
        self::assertNull($t->value(ThresholdKey::ASSET_MAX_AGE_YEARS, null, 2), 'la edad solo existe por tipo');
        self::assertSame([4 => 5], $t->bySubject(ThresholdKey::ASSET_MAX_AGE_YEARS));
    }

    public function testCadaRolRecibePorDefectoLoQueTrabajaYNuncaLoQueNoVe(): void
    {
        $tecnico = new Recipient('u1', 'TECNICO', 't@x', [1]);
        $compras = new Recipient('u2', 'COMPRAS', 'c@x', null);
        $auditor = new Recipient('u3', 'AUDITOR', 'a@x', null);
        self::assertTrue($tecnico->wants(AlertKind::INK_LOW)['enabled']);
        self::assertFalse($tecnico->wants(AlertKind::DEPRECIATION_ENDING)['enabled'], 'el técnico no ve costos');
        self::assertTrue($compras->wants(AlertKind::DEPRECIATION_ENDING)['enabled']);
        self::assertFalse($compras->wants(AlertKind::LICENSE_SEATS)['enabled'], 'Compras no ve licencias');
        self::assertFalse($auditor->wants(AlertKind::CONSUMABLE_LOW)['enabled'], 'el auditor no recibe nada por defecto');
        // Una preferencia guardada no abre lo que el rol no ve.
        $forzado = new Recipient('u4', 'TECNICO', null, null, ['depreciation_ending' => ['enabled' => true, 'email' => true, 'in_app' => true, 'lead' => 6]]);
        self::assertFalse($forzado->wants(AlertKind::DEPRECIATION_ENDING)['enabled']);
    }

    public function testUnAvisoLlegaSoloAQuienLoPidioDentroDeSusSedes(): void
    {
        $hoy = new \DateTimeImmutable('2026-12-01');
        $apagado = new Recipient('u1', 'TECNICO', 't@x', [1], ['ink_low' => ['enabled' => false, 'email' => true, 'in_app' => true, 'lead' => null]]);
        $sede1 = new Recipient('u2', 'TECNICO', 't@x', [1]);
        self::assertFalse($apagado->shouldReceive(AlertKind::INK_LOW, 1, null, $hoy), 'lo apagó en su perfil');
        self::assertTrue($sede1->shouldReceive(AlertKind::INK_LOW, 1, null, $hoy));
        self::assertFalse($sede1->shouldReceive(AlertKind::INK_LOW, 2, null, $hoy), 'otra sede');
        self::assertTrue($sede1->shouldReceive(AlertKind::LICENSE_SEATS, null, null, $hoy), 'las licencias son globales');
        $sinCanal = new Recipient('u3', 'TECNICO', null, [1], ['ink_low' => ['enabled' => true, 'email' => false, 'in_app' => false, 'lead' => null]]);
        self::assertFalse($sinCanal->shouldReceive(AlertKind::INK_LOW, 1, null, $hoy), 'sin canal no hay a dónde mandarlo');
    }

    public function testLaDepreciacionLlegaConLaAnticipacionDeCadaPersona(): void
    {
        $hoy = new \DateTimeImmutable('2026-12-01');
        $vence = new \DateTimeImmutable('2027-04-30');
        $porDefecto = new Recipient('u1', 'COMPRAS', 'c@x', null);
        $seisMeses = new Recipient('u2', 'ADMIN_TI', 'a@x', null, ['depreciation_ending' => ['enabled' => true, 'email' => true, 'in_app' => true, 'lead' => 6]]);
        self::assertFalse($porDefecto->shouldReceive(AlertKind::DEPRECIATION_ENDING, 1, $vence, $hoy), '3 meses: todavía no');
        self::assertTrue($seisMeses->shouldReceive(AlertKind::DEPRECIATION_ENDING, 1, $vence, $hoy));
    }

    public function testCadaAvisoTieneSuReglaYLosNuevosNoCopianAAdministradores(): void
    {
        foreach (AlertKind::cases() as $k) {
            $evento = EventoNotificacion::from($k->event());
            self::assertTrue($evento->esAviso(), $k->value);
            foreach ($k->defaultRoles() as $rol) {
                self::assertTrue($k->allows($rol), "{$k->value} por defecto para {$rol} pero no permitido");
            }
        }
        self::assertTrue(EventoNotificacion::STOCK_BAJO->reglaPorDefecto()->copiarAdmins, 'stock bajo conserva la copia (decisión del usuario)');
        self::assertTrue(EventoNotificacion::GARANTIA_POR_VENCER->reglaPorDefecto()->copiarAdmins);
        self::assertFalse(EventoNotificacion::TINTA_BAJA->reglaPorDefecto()->copiarAdmins);
        self::assertTrue(EventoNotificacion::ASIGNACION->reglaPorDefecto()->copiarAdmins, 'los eventos de antes no cambian');
        self::assertFalse(EventoNotificacion::ASIGNACION->esAviso());
    }
}

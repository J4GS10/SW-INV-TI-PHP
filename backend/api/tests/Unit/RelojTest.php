<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\Reloj;
use PHPUnit\Framework\TestCase;

/** Días de la organización convertidos a instantes UTC de la base (filtros «desde/hasta» y cierre mensual). */
final class RelojTest extends TestCase
{
    public function testUnDiaDeGuatemalaVaDeLasSeisUtcALasSeisDelDiaSiguiente(): void
    {
        self::assertSame('2026-12-02 06:00:00.000000', Reloj::inicioDiaLocal('2026-12-02', 'America/Guatemala'));
        self::assertSame('2026-12-03 05:59:59.999999', Reloj::finDiaLocal('2026-12-02', 'America/Guatemala'));
    }

    public function testUnMovimientoALasVeinteHorasLocalesCaeEnSuDia(): void
    {
        // 20:00 en Guatemala = 02:00 UTC del día siguiente: antes quedaba fuera del «hasta» de ese día.
        $movimiento = (string) Reloj::aBd(new \DateTimeImmutable('2026-11-30 20:00:00', new \DateTimeZone('America/Guatemala')));
        self::assertSame('2026-12-01 02:00:00.000000', $movimiento);
        self::assertLessThanOrEqual(Reloj::finDiaLocal('2026-11-30', 'America/Guatemala'), $movimiento);
        self::assertGreaterThan(Reloj::finDiaLocal('2026-11-29', 'America/Guatemala'), $movimiento);
    }

    public function testEnUtcNoCambiaNada(): void
    {
        self::assertSame('2026-12-02 00:00:00.000000', Reloj::inicioDiaLocal('2026-12-02', 'UTC'));
        self::assertSame('2026-12-02 23:59:59.999999', Reloj::finDiaLocal('2026-12-02', 'UTC'));
    }

    public function testUnDiaMalEscritoSeRechaza(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Reloj::inicioDiaLocal('02/12/2026', 'America/Guatemala');
    }
}

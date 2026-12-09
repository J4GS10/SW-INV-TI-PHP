<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\Calendario;
use App\Esquema\MigracionOracle;
use PHPUnit\Framework\TestCase;

/** Migraciones que se pueden repetir tras un despliegue a medias, y «hoy» en la zona de la organización. */
final class MigracionRepetibleTest extends TestCase
{
    public function testCadaSentenciaIgnoraSoloElErrorDeYaAplicada(): void
    {
        self::assertSame([-955], MigracionOracle::codigosYaAplicado('CREATE TABLE "X" ("A" NUMBER)'));
        self::assertSame([-955, -1408], MigracionOracle::codigosYaAplicado("create unique index \"UIX\"\n  on \"X\" (\"A\")"));
        self::assertSame([-942], MigracionOracle::codigosYaAplicado('DROP TABLE "X"'));
        self::assertSame([-1418], MigracionOracle::codigosYaAplicado('DROP INDEX "UIX"'));
        self::assertSame([-2289], MigracionOracle::codigosYaAplicado('DROP SEQUENCE "S"'));
        self::assertSame([-1430], MigracionOracle::codigosYaAplicado('ALTER TABLE "X" ADD ("B" NUMBER)'));
        self::assertSame([-904], MigracionOracle::codigosYaAplicado('ALTER TABLE "X" DROP COLUMN "B"'));
        self::assertSame([-2443], MigracionOracle::codigosYaAplicado('ALTER TABLE "X" DROP CONSTRAINT "CK"'));
    }

    public function testLosDatosYElPlsqlNoSeEnvuelven(): void
    {
        foreach (['INSERT INTO "X" VALUES (1)', 'UPDATE "X" SET "A" = 2', 'DELETE FROM "X"', 'BEGIN NULL; END;', 'CREATE OR REPLACE VIEW "V" AS SELECT 1 FROM DUAL'] as $sql) {
            self::assertSame($sql, MigracionOracle::repetible($sql), 'Un error ahí es real y debe detener la migración.');
        }
    }

    public function testLaSentenciaEnvueltaConservaLasComillas(): void
    {
        self::assertSame(
            "BEGIN EXECUTE IMMEDIATE 'ALTER TABLE \"X\" ADD (\"E\" VARCHAR2(10) DEFAULT ''NUEVO'')'; "
            .'EXCEPTION WHEN OTHERS THEN IF SQLCODE NOT IN (-1430) THEN RAISE; END IF; END;',
            MigracionOracle::repetible("  ALTER TABLE \"X\" ADD (\"E\" VARCHAR2(10) DEFAULT 'NUEVO')  "),
        );
    }

    public function testHoyEsElDiaDeLaOrganizacionNoElDeUtc(): void
    {
        $nocheEnGuatemala = new \DateTimeImmutable('2026-12-09 03:30:00', new \DateTimeZone('UTC'));
        self::assertSame('2026-12-08', Calendario::hoyEn('America/Guatemala', $nocheEnGuatemala), 'A las 21:30 locales sigue siendo el 8.');
        self::assertSame('2026-12-09', Calendario::hoyEn('Europe/Rome', $nocheEnGuatemala));
    }
}

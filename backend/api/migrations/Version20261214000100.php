<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Sin módulo de órdenes de compra (decisión del usuario, 2026-12-10): las órdenes se llevan por correo y el ingreso
 * guarda solo su código (Version20261214000000). Se borran las tablas del flujo antiguo de orden y recepción, que
 * no usa ningún código, y las columnas que las referían en adjuntos y aprobaciones. Si alguna tuviera datos, se
 * detiene antes de tocar nada. No se revierte: el esquema anterior se recupera desde el respaldo del despliegue.
 */
final class Version20261214000100 extends MigracionOracle
{
    private const array TABLES = ['INV_RECEPCION_LINEA', 'INV_RECEPCION', 'INV_ORDEN_COMPRA_LINEA_ACTIVO', 'INV_ORDEN_COMPRA_LINEA', 'INV_ORDEN_COMPRA'];

    private const string OWNERS = 'CASE WHEN "ACT_Activo" IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN "LIC_Licencia" IS NOT NULL THEN 1 ELSE 0 END '
        .'+ CASE WHEN "GRC_Goods_Receipt" IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN "KDX_Evento" IS NOT NULL THEN 1 ELSE 0 END';

    public function getDescription(): string
    {
        return 'Borra las tablas del antiguo módulo de órdenes de compra';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $existing = $this->connection->fetchFirstColumn('SELECT table_name FROM user_tables WHERE table_name IN (\''.implode("', '", self::TABLES).'\')');
        foreach ($existing as $table) {
            $rows = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM \"{$table}\"");
            $this->abortIf($rows > 0, "{$table} tiene {$rows} filas: revíselas antes de borrar el módulo de órdenes de compra.");
        }
        $hasColumn = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM user_tab_columns WHERE table_name = 'INV_ADJUNTO' AND column_name = 'OCO_Orden'");
        if ($hasColumn > 0) {
            $owned = (int) $this->connection->fetchOne('SELECT (SELECT COUNT(*) FROM "INV_ADJUNTO" WHERE "OCO_Orden" IS NOT NULL) '
                .'+ (SELECT COUNT(*) FROM "INV_APROBACION" WHERE "OCO_Orden" IS NOT NULL) FROM dual');
            $this->abortIf($owned > 0, "Hay {$owned} adjuntos o aprobaciones de órdenes de compra: revíselos antes de borrar el módulo.");
            $this->addSql('ALTER TABLE "INV_ADJUNTO" DROP CONSTRAINT "CK_ADJUNTO_UN_SOLO_DUENO"');
            $this->addSql('ALTER TABLE "INV_ADJUNTO" DROP COLUMN "OCO_Orden"');
            $this->addSql('ALTER TABLE "INV_ADJUNTO" ADD CONSTRAINT "CK_ADJUNTO_UN_SOLO_DUENO" CHECK (('.self::OWNERS.') = 1)');
            $this->addSql('ALTER TABLE "INV_APROBACION" DROP COLUMN "OCO_Orden"');
        }
        foreach (self::TABLES as $table) {
            if (\in_array($table, $existing, true)) {
                $this->addSql("DROP TABLE \"{$table}\" CASCADE CONSTRAINTS PURGE");
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Las tablas de órdenes de compra se recuperan desde el respaldo del despliegue.');
    }
}

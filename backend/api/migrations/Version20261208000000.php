<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Una sola toma de inventario abierta por sede y área (2026-12-08). La aplicación lo comprobaba antes de abrir
 * (INVENTORY_COUNT_ALREADY_OPEN), pero dos personas que abrían a la vez pasaban las dos la comprobación y
 * quedaban dos tomas abiertas: faltantes y eventos de kardex duplicados al cerrarlas. Ahora lo garantiza la base.
 *
 * Índice único por función: solo las tomas ABIERTA tienen clave (las demás dan NULL en ambas columnas y Oracle
 * no las indexa), y el área vacía (toma de toda la sede) cuenta como 0.
 */
final class Version20261208000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Índice único: una toma de inventario abierta por sede y área; índice de lecturas por activo';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $duplicadas = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM (SELECT 1 FROM \"INV_TOMA_INVENTARIO\" WHERE \"TOM_Estado\" = 'ABIERTA' "
            .'GROUP BY "SED_Sede", NVL("ARE_Area", 0) HAVING COUNT(*) > 1)');
        $this->abortIf($duplicadas > 0, "Hay {$duplicadas} sede(s) o área(s) con más de una toma de inventario abierta: cierre o anule las sobrantes y repita el despliegue.");

        $this->addSql("CREATE UNIQUE INDEX \"UIX_TOMA_ABIERTA\" ON \"INV_TOMA_INVENTARIO\" (
            CASE WHEN \"TOM_Estado\" = 'ABIERTA' THEN \"SED_Sede\" END,
            CASE WHEN \"TOM_Estado\" = 'ABIERTA' THEN NVL(\"ARE_Area\", 0) END)");
        // El avance de cada escaneo pregunta, por activo, si ya tiene lectura en la toma (TomasStore::avance).
        $this->addSql('CREATE INDEX "IX_TOMA_LECTURA_ACTIVO" ON "INV_TOMA_LECTURA" ("TOM_Toma", "ACT_Activo")');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX "IX_TOMA_LECTURA_ACTIVO"');
        $this->addSql('DROP INDEX "UIX_TOMA_ABIERTA"');
    }
}

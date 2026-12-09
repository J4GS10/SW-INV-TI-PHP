<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Número de línea con formato de teléfono (decisión del 2026-12-09): se guarda en E.164 (+50255551234), como el
 * teléfono de las personas, y no se repite entre equipos en servicio. Solo cambia si sigue como texto libre.
 * Se puede repetir (MigracionOracle).
 */
final class Version20261213000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Tipo de dato PHONE para el número de línea';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_TIPO_ESPECIFICACION" DROP CONSTRAINT "CK_TIPO_ESPEC_DATA_TYPE"');
        $this->addSql("ALTER TABLE \"INV_TIPO_ESPECIFICACION\" ADD CONSTRAINT \"CK_TIPO_ESPEC_DATA_TYPE\" CHECK (\"TES_Data_Type\" IN ('TEXT', 'NUMBER', 'LIST', 'BOOLEAN', 'CATALOG', 'IP', 'MAC', 'IMEI', 'PHONE'))");
        $this->addSql("UPDATE \"INV_TIPO_ESPECIFICACION\" SET \"TES_Data_Type\" = 'PHONE' WHERE LOWER(TRIM(\"TES_Nombre\")) = LOWER('Número de línea') AND \"TES_Data_Type\" = 'TEXT'");
        $this->addSql("DELETE FROM CAT_SPEC_ALLOWED_VALUE WHERE ASV_TES_SPECIFICATION_TYPE IN (SELECT \"TES_Tipo_Especificacion\" FROM \"INV_TIPO_ESPECIFICACION\" WHERE \"TES_Data_Type\" = 'PHONE')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE \"INV_TIPO_ESPECIFICACION\" SET \"TES_Data_Type\" = 'TEXT' WHERE \"TES_Data_Type\" = 'PHONE'");
        $this->addSql('ALTER TABLE "INV_TIPO_ESPECIFICACION" DROP CONSTRAINT "CK_TIPO_ESPEC_DATA_TYPE"');
        $this->addSql("ALTER TABLE \"INV_TIPO_ESPECIFICACION\" ADD CONSTRAINT \"CK_TIPO_ESPEC_DATA_TYPE\" CHECK (\"TES_Data_Type\" IN ('TEXT', 'NUMBER', 'LIST', 'BOOLEAN', 'CATALOG', 'IP', 'MAC', 'IMEI'))");
    }
}

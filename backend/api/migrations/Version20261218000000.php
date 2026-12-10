<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Unir proveedores y modelos duplicados (fase D, decisiones del 2026-12-10): el registro absorbido se archiva y
 * recuerda en cuál quedó y cuándo. Al archivarse libera su nombre y su NIT (Version20261215000000).
 */
final class Version20261218000000 extends MigracionOracle
{
    private const array TABLES = ['PRV' => ['INV_PROVEEDOR', 'PRV_Proveedor', 'PROVEEDOR'], 'MOD' => ['INV_MODELO', 'MOD_Modelo', 'MODELO']];

    public function getDescription(): string
    {
        return 'Proveedores y modelos: en qué registro quedó unido un duplicado y cuándo';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $prefix => [$table, $key, $name]) {
            $this->addSql("ALTER TABLE \"{$table}\" ADD (\"{$prefix}_Merged_Into\" NUMBER, \"{$prefix}_Merged_At\" TIMESTAMP(6))");
            $this->addSql("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"FK_{$name}_MERGED_INTO\" FOREIGN KEY (\"{$prefix}_Merged_Into\") REFERENCES \"{$table}\" (\"{$key}\")");
            $this->addSql("CREATE INDEX \"IX_{$name}_MERGED_INTO\" ON \"{$table}\" (\"{$prefix}_Merged_Into\")");
            $this->addSql("COMMENT ON COLUMN \"{$table}\".\"{$prefix}_Merged_Into\" IS 'Registro en el que se unió este duplicado (queda archivado)'");
            $this->addSql("COMMENT ON COLUMN \"{$table}\".\"{$prefix}_Merged_At\" IS 'Cuándo se unió'");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $prefix => [$table, , $name]) {
            $this->addSql("ALTER TABLE \"{$table}\" DROP CONSTRAINT \"FK_{$name}_MERGED_INTO\"");
            $this->addSql("DROP INDEX \"IX_{$name}_MERGED_INTO\"");
            $this->addSql("ALTER TABLE \"{$table}\" DROP (\"{$prefix}_Merged_Into\", \"{$prefix}_Merged_At\")");
        }
    }
}

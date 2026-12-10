<?php

declare(strict_types=1);

namespace Migraciones;

use App\Db\ClaveFlexible;
use App\Db\LogicalDelete;
use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Sin duplicados desde la base (decisiones del usuario, 2026-12-09):
 *
 * - los nombres de catálogo se comparan sin acentos, espacios ni signos (App\Db\ClaveFlexible), también ante dos
 *   peticiones simultáneas; antes Oracle solo ignoraba mayúsculas y espacios en los extremos;
 * - un registro eliminado (archivado) ya no ocupa su nombre: se puede volver a crear;
 * - el NIT no se repite entre proveedores;
 * - la serie es única por marca: dos fabricantes pueden usar el mismo número.
 *
 * Si ya hubiera repetidos se detiene antes de tocar nada y los nombra.
 */
final class Version20261215000000 extends MigracionOracle
{
    /** Índice => [tabla, columna del nombre, columna que lo acota]. Comparación flexible. */
    private const array NAMES = [
        'UQ_CI_MARCA_NOMBRE' => ['INV_MARCA', 'MAR_Nombre', null],
        'UQ_CI_MODELO_NOMBRE' => ['INV_MODELO', 'MOD_Nombre', 'MAR_Marca'],
        'UQ_CI_PROVEEDOR_NOMBRE' => ['INV_PROVEEDOR', 'PRV_Nombre', null],
        'UQ_CI_PROVEEDOR_NIT' => ['INV_PROVEEDOR', 'PRV_Identificacion_Fiscal', null],
        'UQ_CI_TIPO_ACTIVO_NOMBRE' => ['INV_TIPO_ACTIVO', 'TAC_Nombre', null],
        'UQ_CI_TIPO_CONEXION_NOMBRE' => ['INV_TIPO_CONEXION', 'TCN_Nombre', null],
        'UQ_CI_ESTADO_OPERATIVO_NOMBRE' => ['INV_ESTADO_OPERATIVO', 'EOP_Nombre', null],
        'UQ_CI_TIPO_ESPECIFICACION_NOMBRE' => ['INV_TIPO_ESPECIFICACION', 'TES_Nombre', null],
        'UQ_CI_PAIS_NOMBRE' => ['INV_PAIS', 'PAI_Nombre', null],
        'UQ_CI_DEPARTAMENTO_NOMBRE' => ['INV_DEPARTAMENTO', 'DEP_Nombre', null],
        'UQ_CI_CARGO_NOMBRE' => ['INV_CARGO', 'CAR_Nombre', null],
        'UQ_CI_TIPO_LICENCIA_NOMBRE' => ['INV_TIPO_LICENCIA', 'TLI_Nombre', null],
        'UQ_CI_TIPO_MANTENIMIENTO_NOMBRE' => ['INV_TIPO_MANTENIMIENTO', 'TMA_Nombre', null],
        'UQ_CI_TIPO_MOVIMIENTO_NOMBRE' => ['INV_TIPO_MOVIMIENTO', 'TMO_Nombre', null],
        'UQ_CI_MOTIVO_MOVIMIENTO_NOMBRE' => ['INV_MOTIVO_MOVIMIENTO', 'MMO_Nombre', null],
        'UQ_CI_MOTIVO_BAJA_NOMBRE' => ['INV_MOTIVO_BAJA', 'MBA_Nombre', null],
        'UQ_CI_DESTINO_BAJA_NOMBRE' => ['INV_DESTINO_BAJA', 'DBA_Nombre', null],
        'UQ_CI_CATEGORIA_CONSUMIBLE_NOMBRE' => ['INV_CATEGORIA_CONSUMIBLE', 'CCO_Nombre', null],
        'UQ_CI_TIPO_AREA_NOMBRE' => ['INV_TIPO_AREA', 'TAR_Nombre', null],
        'UQ_CI_TIPO_FALLA_NOMBRE' => ['INV_TIPO_FALLA', 'TFA_Nombre', null],
        'UQ_CI_ACCION_MANTENIMIENTO_NOMBRE' => ['INV_ACCION_MANTENIMIENTO', 'AMA_Nombre', null],
        'UQ_CI_TIPO_DOCUMENTO_NOMBRE' => ['INV_TIPO_DOCUMENTO', 'TDO_Nombre', null],
        'UQ_CI_MODELO_COMERCIAL_NOMBRE' => ['INV_MODELO_COMERCIAL', 'MCO_Nombre', null],
        'UQ_CI_METODO_ACTIVACION_NOMBRE' => ['INV_METODO_ACTIVACION', 'MAC_Nombre', null],
        'UQ_CI_FORMA_CONTEO_NOMBRE' => ['INV_FORMA_CONTEO', 'FCO_Nombre', null],
        'UQ_CI_TIPO_EVIDENCIA_NOMBRE' => ['INV_TIPO_EVIDENCIA', 'TEV_Nombre', null],
    ];

    /** Aquí un signo o un punto cambia el significado («1.5 m» no es «15 m»): solo se libera lo archivado. */
    private const array EXACT = [
        'UQ_CI_CONSUMIBLE_NOMBRE' => ['INV_CONSUMIBLE', ['CON_Nombre']],
        'UQ_CI_SOFTWARE' => ['INV_SOFTWARE', ['SOF_Nombre', 'SOF_Fabricante', 'SOF_Version']],
        'UQ_CI_PAIS_ISO' => ['INV_PAIS', ['PAI_Codigo_ISO']],
        'UQ_CI_TIPO_ACTIVO_PREFIJO' => ['INV_TIPO_ACTIVO', ['TAC_Prefijo']],
    ];

    public function getDescription(): string
    {
        return 'Unicidad de catálogos con clave flexible y solo entre vigentes, NIT único y serie única por marca';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        foreach (self::NAMES as $index => [$table, $column, $within]) {
            $repeated = $this->repeated($table, $column, $within);
            $this->abortIf([] !== $repeated, "{$table}: hay nombres repetidos al ignorar acentos, espacios y signos: ".implode('; ', $repeated).'. Únalos antes de continuar.');
        }
        foreach (self::NAMES as $index => [$table, $column, $within]) {
            $parts = array_filter([null === $within ? null : "\"{$within}\"", ClaveFlexible::de("\"{$column}\"")]);
            $this->replaceIndex($index, $table, $parts);
        }
        foreach (self::EXACT as $index => [$table, $columns]) {
            $this->replaceIndex($index, $table, array_map(static fn (string $c): string => "LOWER(TRIM(\"{$c}\"))", $columns));
        }
        $this->dropOldConstraints();

        $this->addSql('ALTER TABLE "INV_ACTIVO" ADD ("ACT_MAR_Brand" NUMBER(10))');
        $this->addSql("COMMENT ON COLUMN \"INV_ACTIVO\".\"ACT_MAR_Brand\" IS 'Marca del modelo, copiada por TRG_ACT_BRAND y TRG_MOD_BRAND: la serie es única dentro de ella'");
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE TRIGGER TRG_ACT_BRAND
                BEFORE INSERT OR UPDATE OF "MOD_Modelo" ON "INV_ACTIVO" FOR EACH ROW
            BEGIN
                SELECT MAX("MAR_Marca") INTO :NEW."ACT_MAR_Brand" FROM "INV_MODELO" WHERE "MOD_Modelo" = :NEW."MOD_Modelo";
            END;
            SQL);
        // Corregir la marca de un modelo mueve la de todos sus equipos (la aplicación lo hace sin filtro de sede).
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE TRIGGER TRG_MOD_BRAND
                AFTER UPDATE OF "MAR_Marca" ON "INV_MODELO" FOR EACH ROW
                WHEN (NEW."MAR_Marca" <> OLD."MAR_Marca")
            BEGIN
                UPDATE "INV_ACTIVO" SET "ACT_MAR_Brand" = :NEW."MAR_Marca" WHERE "MOD_Modelo" = :NEW."MOD_Modelo";
            END;
            SQL);
        $this->addSql('UPDATE "INV_ACTIVO" a SET a."ACT_MAR_Brand" = (SELECT m."MAR_Marca" FROM "INV_MODELO" m WHERE m."MOD_Modelo" = a."MOD_Modelo") WHERE a."ACT_MAR_Brand" IS NULL');
        $this->addSql('ALTER TABLE "INV_ACTIVO" MODIFY ("ACT_MAR_Brand" NOT NULL)');
        // Sin serie (unidad por completar) no compara: Oracle sí rechaza dos claves (marca, nulo) iguales.
        $this->addSql('CREATE UNIQUE INDEX "UQ_ACTIVO_SERIE_MARCA" ON "INV_ACTIVO" (CASE WHEN "ACT_Serie_Fabricante" IS NOT NULL THEN "ACT_MAR_Brand" END, LOWER(TRIM("ACT_Serie_Fabricante")))');
        $this->addSql('ALTER TABLE "INV_ACTIVO" DROP CONSTRAINT "UQ_ACTIVO_SERIE_FABRICANTE" DROP INDEX');
        $this->addSql('DROP INDEX "UQ_CI_ACTIVO_SERIE"');
        // Buscar por serie sin saber la marca (escáner, toma física).
        $this->addSql('CREATE INDEX "IX_ACTIVO_SERIE" ON "INV_ACTIVO" (LOWER("ACT_Serie_Fabricante"))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX "IX_ACTIVO_SERIE"');
        $this->addSql('CREATE UNIQUE INDEX "UQ_CI_ACTIVO_SERIE" ON "INV_ACTIVO" (LOWER(TRIM("ACT_Serie_Fabricante")))');
        $this->addSql('ALTER TABLE "INV_ACTIVO" ADD CONSTRAINT "UQ_ACTIVO_SERIE_FABRICANTE" UNIQUE ("ACT_Serie_Fabricante")');
        $this->addSql('DROP INDEX "UQ_ACTIVO_SERIE_MARCA"');
        $this->addSql('DROP TRIGGER TRG_MOD_BRAND');
        $this->addSql('DROP TRIGGER TRG_ACT_BRAND');
        $this->addSql('ALTER TABLE "INV_ACTIVO" DROP COLUMN "ACT_MAR_Brand"');
        foreach (self::NAMES as $index => [$table, $column, $within]) {
            $this->addSql("DROP INDEX \"{$index}\"");
            if ('UQ_CI_PROVEEDOR_NIT' !== $index) {
                $this->addSql("CREATE UNIQUE INDEX \"{$index}\" ON \"{$table}\" (".(null === $within ? '' : "\"{$within}\", ")."LOWER(TRIM(\"{$column}\")))");
            }
        }
        foreach (self::EXACT as $index => [$table, $columns]) {
            $this->addSql("DROP INDEX \"{$index}\"");
            $this->addSql("CREATE UNIQUE INDEX \"{$index}\" ON \"{$table}\" (".implode(', ', array_map(static fn (string $c): string => "LOWER(TRIM(\"{$c}\"))", $columns)).')');
        }
    }

    /**
     * Las restricciones UNIQUE anteriores sobre esos mismos nombres (muchas sin nombre propio) comparan también lo
     * archivado: con ellas un registro eliminado seguiría ocupando su nombre. Los índices de arriba las sustituyen.
     */
    private function dropOldConstraints(): void
    {
        $covered = [];
        foreach (self::NAMES as [$table, $column, $within]) {
            $covered[$table][] = array_values(array_filter([$within, $column]));
        }
        foreach (self::EXACT as [$table, $columns]) {
            $covered[$table][] = $columns;
        }
        $rows = $this->connection->fetchAllAssociative('SELECT c.table_name AS T, c.constraint_name AS C, k.column_name AS K FROM user_constraints c '
            ."JOIN user_cons_columns k ON k.constraint_name = c.constraint_name WHERE c.constraint_type = 'U'");
        $constraints = [];
        foreach ($rows as $row) {
            $constraints[(string) $row['T']][(string) $row['C']][] = (string) $row['K'];
        }
        foreach ($covered as $table => $sets) {
            foreach ($constraints[$table] ?? [] as $name => $columns) {
                foreach ($sets as $set) {
                    if ([] === array_diff($columns, $set) && [] === array_diff($set, $columns)) {
                        $this->addSql("ALTER TABLE \"{$table}\" DROP CONSTRAINT \"{$name}\" DROP INDEX");
                    }
                }
            }
        }
    }

    /** @param array<int, string> $parts */
    private function replaceIndex(string $index, string $table, array $parts): void
    {
        if (\in_array($table, LogicalDelete::TABLES, true)) {
            $parts = array_map(static fn (string $p): string => "CASE WHEN ORA_ARCHIVE_STATE = '0' THEN {$p} END", $parts);
        }
        $this->addSql("DROP INDEX \"{$index}\"");
        $this->addSql("CREATE UNIQUE INDEX \"{$index}\" ON \"{$table}\" (".implode(', ', $parts).')');
    }

    /** @return list<string> the live names that the new index would reject */
    private function repeated(string $table, string $column, ?string $within): array
    {
        $key = ClaveFlexible::de("\"{$column}\"");
        $group = (null === $within ? '' : "\"{$within}\", ").$key;

        return array_map('strval', $this->connection->fetchFirstColumn(
            "SELECT MIN(\"{$column}\") || ' / ' || MAX(\"{$column}\") FROM \"{$table}\" WHERE {$key} IS NOT NULL GROUP BY {$group} HAVING COUNT(*) > 1"));
    }
}

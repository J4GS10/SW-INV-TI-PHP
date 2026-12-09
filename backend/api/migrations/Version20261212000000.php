<?php

declare(strict_types=1);

namespace Migraciones;

use App\Catalogo\Domain\StandardSpecifications;
use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Características con formato (decisión del 2026-12-09): las que se escribían a mano pasan a su tipo estándar
 * (App\Catalogo\Domain\StandardSpecifications): número con unidad y rango (Potencia en VA, Contador de páginas,
 * Puertos), lista cerrada (Tipo de RAM, Velocidad, Tipo de disco, Interfaz, Tecnología de impresión), sí/no
 * (Impresión a color) y los formatos nuevos IP, MAC e IMEI, que además no se repiten entre equipos en servicio.
 *
 * Solo cambia las que siguen como texto libre: lo que TI ya configuró de otra forma se respeta. Los equipos con
 * procesador (laptop, computadora de escritorio…) reciben, opcionales, Tarjeta Gráfica, Tipo de RAM y Tipo de
 * disco si aún no las tienen. Se puede repetir (MigracionOracle).
 */
final class Version20261212000000 extends MigracionOracle
{
    /** Opcionales que se agregan a todo tipo de activo que pide Procesador. */
    private const array COMPUTER_OPTIONAL = ['Tarjeta Gráfica', 'Tipo de RAM', 'Tipo de disco'];

    public function getDescription(): string
    {
        return 'Características con formato: número, lista cerrada, sí/no, IP, MAC e IMEI';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_TIPO_ESPECIFICACION" DROP CONSTRAINT "CK_TIPO_ESPEC_DATA_TYPE"');
        $this->addSql("ALTER TABLE \"INV_TIPO_ESPECIFICACION\" ADD CONSTRAINT \"CK_TIPO_ESPEC_DATA_TYPE\" CHECK (\"TES_Data_Type\" IN ('TEXT', 'NUMBER', 'LIST', 'BOOLEAN', 'CATALOG', 'IP', 'MAC', 'IMEI'))");

        // The computers' optional specifications must exist before they are assigned.
        foreach (self::COMPUTER_OPTIONAL as $name) {
            [$type, $unit, $min, $max] = StandardSpecifications::of($name) ?? throw new \LogicException($name);
            $this->addSql('INSERT INTO "INV_TIPO_ESPECIFICACION" ("TES_Nombre", "TES_Data_Type", "TES_Unidad_Medida", "TES_Min_Value", "TES_Max_Value")
                SELECT :n, :d, :u, :mn, :mx FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM "INV_TIPO_ESPECIFICACION" WHERE LOWER(TRIM("TES_Nombre")) = LOWER(:n))',
                ['n' => $name, 'd' => $type, 'u' => $unit, 'mn' => $min, 'mx' => $max]);
        }
        foreach (self::COMPUTER_OPTIONAL as $name) {
            $this->addSql('INSERT INTO "INV_ESPECIFICACION_TIPO_ACTIVO" ("TAC_Tipo_Activo", "TES_Tipo_Especificacion", "ETA_Obligatoria", "ETA_Orden")
                SELECT eta."TAC_Tipo_Activo", t."TES_Tipo_Especificacion", 0,
                       (SELECT NVL(MAX(o."ETA_Orden"), 0) + 10 FROM "INV_ESPECIFICACION_TIPO_ACTIVO" o WHERE o."TAC_Tipo_Activo" = eta."TAC_Tipo_Activo")
                FROM "INV_ESPECIFICACION_TIPO_ACTIVO" eta
                JOIN "INV_TIPO_ESPECIFICACION" p ON p."TES_Tipo_Especificacion" = eta."TES_Tipo_Especificacion" AND p."TES_Nombre" = \'Procesador\'
                JOIN "INV_TIPO_ESPECIFICACION" t ON LOWER(TRIM(t."TES_Nombre")) = LOWER(:n)
                WHERE NOT EXISTS (SELECT 1 FROM "INV_ESPECIFICACION_TIPO_ACTIVO" x WHERE x."TAC_Tipo_Activo" = eta."TAC_Tipo_Activo" AND x."TES_Tipo_Especificacion" = t."TES_Tipo_Especificacion")',
                ['n' => $name]);
        }

        foreach (StandardSpecifications::DEFINITIONS as $name => $definition) {
            [$type, $unit, $min, $max] = $definition;
            $list = $definition[4];
            if ('CATALOG' === $type) {
                continue;
            }
            // Only what is still free text: a type IT already set differently is left alone.
            $this->addSql('UPDATE "INV_TIPO_ESPECIFICACION" SET "TES_Data_Type" = :d,
                    "TES_Unidad_Medida" = NVL("TES_Unidad_Medida", :u),
                    "UME_Unidad" = NVL("UME_Unidad", (SELECT u."UME_Unidad" FROM "INV_UNIDAD_MEDIDA" u WHERE u."UME_Simbolo" = :u FETCH FIRST 1 ROWS ONLY)),
                    "TES_Min_Value" = NVL("TES_Min_Value", :mn), "TES_Max_Value" = NVL("TES_Max_Value", :mx)
                WHERE LOWER(TRIM("TES_Nombre")) = LOWER(:n) AND "TES_Data_Type" = \'TEXT\'',
                ['d' => $type, 'u' => $unit, 'mn' => $min, 'mx' => $max, 'n' => $name]);
            if ('LIST' === $type) {
                // Each asset type that uses the list starts with the standard values, unless it keeps a list of its own
                // (any value outside the standard one): what IT wrote is not mixed with what the migration brings.
                $standard = [];
                $params = ['n' => $name];
                foreach ($list ?? [] as $i => $value) {
                    $standard[] = ":s{$i}";
                    $params["s{$i}"] = $value;
                }
                $in = implode(', ', $standard);
                foreach ($list ?? [] as $position => $value) {
                    $this->addSql("INSERT INTO CAT_SPEC_ALLOWED_VALUE (ASV_TAC_Asset_Type, ASV_TES_Specification_Type, ASV_Value, ASV_Sort_Order)
                        SELECT eta.\"TAC_Tipo_Activo\", t.\"TES_Tipo_Especificacion\", :v, :o
                        FROM \"INV_ESPECIFICACION_TIPO_ACTIVO\" eta JOIN \"INV_TIPO_ESPECIFICACION\" t ON t.\"TES_Tipo_Especificacion\" = eta.\"TES_Tipo_Especificacion\"
                        WHERE LOWER(TRIM(t.\"TES_Nombre\")) = LOWER(:n) AND t.\"TES_Data_Type\" = 'LIST'
                          AND NOT EXISTS (SELECT 1 FROM CAT_SPEC_ALLOWED_VALUE a WHERE a.ASV_TAC_Asset_Type = eta.\"TAC_Tipo_Activo\"
                                AND a.ASV_TES_Specification_Type = t.\"TES_Tipo_Especificacion\" AND (a.ASV_Value = :v OR a.ASV_Value NOT IN ({$in})))",
                        ['v' => $value, 'o' => ($position + 1) * 10, ...$params]);
                }
            } else {
                // A number, yes/no or format has no list: an old «Sí / No» list would only shadow the type.
                $this->addSql('DELETE FROM CAT_SPEC_ALLOWED_VALUE WHERE ASV_TES_Specification_Type IN (SELECT "TES_Tipo_Especificacion" FROM "INV_TIPO_ESPECIFICACION"
                    WHERE LOWER(TRIM("TES_Nombre")) = LOWER(:n) AND "TES_Data_Type" = :d)', ['n' => $name, 'd' => $type]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE "INV_TIPO_ESPECIFICACION" SET "TES_Data_Type" = \'TEXT\' WHERE "TES_Data_Type" IN (\'IP\', \'MAC\', \'IMEI\')');
        $this->addSql('ALTER TABLE "INV_TIPO_ESPECIFICACION" DROP CONSTRAINT "CK_TIPO_ESPEC_DATA_TYPE"');
        $this->addSql("ALTER TABLE \"INV_TIPO_ESPECIFICACION\" ADD CONSTRAINT \"CK_TIPO_ESPEC_DATA_TYPE\" CHECK (\"TES_Data_Type\" IN ('TEXT', 'NUMBER', 'LIST', 'BOOLEAN', 'CATALOG'))");
    }
}

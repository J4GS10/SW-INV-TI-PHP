<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Todo equipo tiene dónde está (App\Ubicacion\Bodegas). Los que quedaron sin área (altas, ingresos, devoluciones
 * sin destino, salidas de personas) pasan a la bodega de su sede. La sede que no tiene bodega recibe la primera,
 * «Bodega de TI», en su primer edificio y piso, o en un «Edificio principal», piso 1, si no tiene ninguno.
 *
 * Cada equipo ubicado deja una línea en el kardex (CAMBIO_DATOS, con el área de destino y el motivo), así la
 * trazabilidad dice cuándo y por qué apareció en la bodega. Los dados de baja no se tocan: ya no están en el
 * inventario. Se puede repetir: solo actúa sobre los que siguen sin área.
 */
final class Version20261221000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Bodega de TI en cada sede y equipos sin área ubicados en ella, con su línea de kardex';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DECLARE
                v_tipo     NUMBER;
                v_baja     NUMBER;
                v_edificio NUMBER;
                v_nivel    NUMBER;
                v_bodega   NUMBER;
            BEGIN
                SELECT MIN("TAR_Tipo_Area") INTO v_tipo FROM "INV_TIPO_AREA" WHERE "TAR_Codigo" = 'BODEGA';
                IF v_tipo IS NULL THEN
                    INSERT INTO "INV_TIPO_AREA" ("TAR_Nombre", "TAR_Codigo", "TAR_Orden", "TAR_Activo")
                    VALUES ('Bodega', 'BODEGA', 0, 1) RETURNING "TAR_Tipo_Area" INTO v_tipo;
                END IF;
                SELECT MIN("EOP_Estado_Operativo") INTO v_baja FROM "INV_ESTADO_OPERATIVO" WHERE "EOP_Nombre" = 'Baja';

                FOR s IN (SELECT DISTINCT a."SED_Sede" FROM "INV_ACTIVO" a
                          WHERE a."ARE_Area_Ubicacion" IS NULL AND a."SED_Sede" IS NOT NULL
                            AND (v_baja IS NULL OR a."EOP_Estado_Operativo" <> v_baja)) LOOP
                    SELECT MIN(ar."ARE_Area") INTO v_bodega FROM "INV_AREA" ar
                      JOIN "INV_NIVEL" n ON n."NIV_Nivel" = ar."NIV_Nivel" JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio"
                     WHERE ar."TAR_Tipo_Area" = v_tipo AND e."SED_Sede" = s."SED_Sede";
                    IF v_bodega IS NULL THEN
                        SELECT MIN("EDI_Edificio") INTO v_edificio FROM "INV_EDIFICIO" WHERE "SED_Sede" = s."SED_Sede";
                        IF v_edificio IS NULL THEN
                            INSERT INTO "INV_EDIFICIO" ("EDI_Nombre", "SED_Sede") VALUES ('Edificio principal', s."SED_Sede")
                            RETURNING "EDI_Edificio" INTO v_edificio;
                        END IF;
                        SELECT MIN("NIV_Nivel") INTO v_nivel FROM "INV_NIVEL" WHERE "EDI_Edificio" = v_edificio;
                        IF v_nivel IS NULL THEN
                            INSERT INTO "INV_NIVEL" ("NIV_Numero_Piso", "EDI_Edificio") VALUES ('1', v_edificio)
                            RETURNING "NIV_Nivel" INTO v_nivel;
                        END IF;
                        INSERT INTO "INV_AREA" ("ARE_Nombre", "ARE_Tipo_Acceso", "TAR_Tipo_Area", "NIV_Nivel")
                        VALUES ('Bodega de TI', 'Restringido', v_tipo, v_nivel) RETURNING "ARE_Area" INTO v_bodega;
                    END IF;

                    FOR a IN (SELECT "ACT_Activo", "ACT_Codigo_Interno" FROM "INV_ACTIVO"
                              WHERE "ARE_Area_Ubicacion" IS NULL AND "SED_Sede" = s."SED_Sede"
                                AND (v_baja IS NULL OR "EOP_Estado_Operativo" <> v_baja)
                              ORDER BY "ACT_Activo" FOR UPDATE) LOOP
                        UPDATE "INV_ACTIVO" SET "ARE_Area_Ubicacion" = v_bodega WHERE "ACT_Activo" = a."ACT_Activo";
                        INSERT INTO "INV_KARDEX" ("KDX_Fecha", "KDX_Tipo", "KDX_Objeto", "ACT_Activo", "KDX_Referencia",
                            "KDX_Destino_Area", "KDX_Destino_Sede", "KDX_Motivo", "KDX_Detalle", "SED_Sede", "KDX_Migrado")
                        VALUES (SYS_EXTRACT_UTC(SYSTIMESTAMP), 'CAMBIO_DATOS', 'ACTIVO', a."ACT_Activo", a."ACT_Codigo_Interno",
                            v_bodega, s."SED_Sede", 'Ubicado en la bodega de su sede: no tenía área',
                            '{"campo": "ARE_Area_Ubicacion", "antes": null, "despues": ' || v_bodega || ', "origen": "MIGRACION_BODEGA"}',
                            s."SED_Sede", 0);
                    END LOOP;
                END LOOP;
                COMMIT;
            END;
            SQL);
    }

    public function down(Schema $schema): void
    {
        // El kardex no se borra ni se modifica: la ubicación asignada queda como parte de la historia.
    }
}

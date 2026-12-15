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
 * Antes que la bodega: un equipo entregado a una persona queda en el área de su custodia vigente, y un componente,
 * donde está el equipo que lo lleva.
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

                PROCEDURE ubicar(p_activo VARCHAR2, p_codigo VARCHAR2, p_area NUMBER, p_sede NUMBER, p_motivo VARCHAR2, p_origen VARCHAR2) IS
                BEGIN
                    UPDATE "INV_ACTIVO" SET "ARE_Area_Ubicacion" = p_area WHERE "ACT_Activo" = p_activo AND "ARE_Area_Ubicacion" IS NULL;
                    IF SQL%ROWCOUNT = 1 THEN
                        INSERT INTO "INV_KARDEX" ("KDX_Fecha", "KDX_Tipo", "KDX_Objeto", "ACT_Activo", "KDX_Referencia",
                            "KDX_Destino_Area", "KDX_Destino_Sede", "KDX_Motivo", "KDX_Detalle", "SED_Sede", "KDX_Migrado")
                        VALUES (SYS_EXTRACT_UTC(SYSTIMESTAMP), 'CAMBIO_DATOS', 'ACTIVO', p_activo, p_codigo, p_area, p_sede, p_motivo,
                            '{"campo": "ARE_Area_Ubicacion", "antes": null, "despues": ' || p_area || ', "origen": "' || p_origen || '"}', p_sede, 0);
                    END IF;
                END;
            BEGIN
                SELECT MIN("TAR_Tipo_Area") INTO v_tipo FROM "INV_TIPO_AREA" WHERE "TAR_Codigo" = 'BODEGA';
                IF v_tipo IS NULL THEN
                    -- Un tipo «Bodega» creado a mano (sin código) se adopta: crear otro chocaría con su nombre.
                    SELECT MIN("TAR_Tipo_Area") INTO v_tipo FROM "INV_TIPO_AREA" WHERE UPPER(TRIM("TAR_Nombre")) = 'BODEGA';
                    IF v_tipo IS NOT NULL THEN
                        UPDATE "INV_TIPO_AREA" SET "TAR_Codigo" = 'BODEGA' WHERE "TAR_Tipo_Area" = v_tipo;
                    ELSE
                        INSERT INTO "INV_TIPO_AREA" ("TAR_Nombre", "TAR_Codigo", "TAR_Orden", "TAR_Activo")
                        VALUES ('Bodega', 'BODEGA', 0, 1) RETURNING "TAR_Tipo_Area" INTO v_tipo;
                    END IF;
                END IF;
                SELECT MIN("EOP_Estado_Operativo") INTO v_baja FROM "INV_ESTADO_OPERATIVO" WHERE "EOP_Nombre" = 'Baja';

                -- 1. Entregado a una persona: está donde dice su custodia vigente.
                FOR a IN (SELECT ac."ACT_Activo", ac."ACT_Codigo_Interno", ac."SED_Sede", m."ARE_Area" FROM "INV_ACTIVO" ac
                          JOIN "INV_MOVIMIENTO" m ON m."ACT_Activo" = ac."ACT_Activo" AND m."MOV_Fecha_Devolucion" IS NULL
                          WHERE ac."ARE_Area_Ubicacion" IS NULL AND m."ARE_Area" IS NOT NULL
                            AND (v_baja IS NULL OR ac."EOP_Estado_Operativo" <> v_baja)) LOOP
                    ubicar(a."ACT_Activo", a."ACT_Codigo_Interno", a."ARE_Area", a."SED_Sede", 'Ubicado donde está su custodia: no tenía área', 'MIGRACION_CUSTODIA');
                END LOOP;
                -- 2. Componente: está dentro de su equipo.
                FOR a IN (SELECT c."ACT_Activo", c."ACT_Codigo_Interno", p."SED_Sede", p."ARE_Area_Ubicacion" "AREA" FROM "INV_ACTIVO" c
                          JOIN "INV_ACTIVO" p ON p."ACT_Activo" = c."ACT_Activo_Padre"
                          WHERE c."ARE_Area_Ubicacion" IS NULL AND p."ARE_Area_Ubicacion" IS NOT NULL
                            AND (v_baja IS NULL OR c."EOP_Estado_Operativo" <> v_baja)) LOOP
                    ubicar(a."ACT_Activo", a."ACT_Codigo_Interno", a."AREA", a."SED_Sede", 'Ubicado con el equipo donde está instalado: no tenía área', 'MIGRACION_COMPONENTE');
                END LOOP;
                -- 3. Lo demás: en la bodega de su sede.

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
                        ubicar(a."ACT_Activo", a."ACT_Codigo_Interno", v_bodega, s."SED_Sede", 'Ubicado en la bodega de su sede: no tenía área', 'MIGRACION_BODEGA');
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

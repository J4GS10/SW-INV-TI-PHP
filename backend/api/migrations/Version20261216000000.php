<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Una persona se registra una sola vez (decisión del usuario, 2026-12-09): además del correo, no se repiten su código
 * de empleado dentro del país ni su documento de identidad (DPI/DNI). El documento se guarda cifrado, con una huella
 * HMAC que impone la unicidad sin dejarlo en claro y cuatro cifras para reconocerlo en pantalla.
 */
final class Version20261216000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Código de empleado único por país y documento de identidad cifrado y único';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_PERSONA" ADD ("PER_Employee_Code" VARCHAR2(30 CHAR), "PER_PAI_Country" NUMBER(10), '
            .'"PER_National_Id_Country" VARCHAR2(2 CHAR), "PER_National_Id_Enc" VARCHAR2(500 CHAR), '
            .'"PER_National_Id_Hash" VARCHAR2(64 CHAR), "PER_National_Id_Hint" VARCHAR2(20 CHAR))');
        $this->addSql('ALTER TABLE "INV_PERSONA" ADD CONSTRAINT "CK_PERSONA_DOCUMENTO" CHECK ('
            .'("PER_National_Id_Enc" IS NULL AND "PER_National_Id_Hash" IS NULL AND "PER_National_Id_Country" IS NULL AND "PER_National_Id_Hint" IS NULL) OR '
            .'("PER_National_Id_Enc" IS NOT NULL AND "PER_National_Id_Hash" IS NOT NULL AND "PER_National_Id_Country" IS NOT NULL AND "PER_National_Id_Hint" IS NOT NULL))');
        foreach ([
            'PER_Employee_Code' => 'Código de empleado, único dentro del país de su sede',
            'PER_PAI_Country' => 'País de la sede de la persona, calculado por TRG_PER_COUNTRY',
            'PER_National_Id_Country' => 'País (ISO) que emitió el documento de identidad',
            'PER_National_Id_Enc' => 'DPI, DNI u otro documento, cifrado; solo ADMIN_TI lo consulta completo y queda auditado',
            'PER_National_Id_Hash' => 'Huella HMAC del país y número: impide registrar dos veces a la misma persona',
            'PER_National_Id_Hint' => 'Cifras que se muestran para reconocer el documento',
        ] as $column => $comment) {
            $this->addSql("COMMENT ON COLUMN \"INV_PERSONA\".\"{$column}\" IS '{$comment}'");
        }
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE TRIGGER TRG_PER_COUNTRY
                BEFORE INSERT OR UPDATE OF "SED_Sede" ON "INV_PERSONA" FOR EACH ROW
            BEGIN
                SELECT MAX(e."PAI_Pais") INTO :NEW."PER_PAI_Country" FROM "INV_SEDE" s
                  JOIN "INV_MUNICIPIO" m ON m."MUN_Municipio" = s."MUN_Municipio"
                  JOIN "INV_ESTADO" e ON e."EST_Estado" = m."EST_Estado"
                 WHERE s."SED_Sede" = :NEW."SED_Sede";
            END;
            SQL);
        $this->addSql('UPDATE "INV_PERSONA" SET "SED_Sede" = "SED_Sede" WHERE "SED_Sede" IS NOT NULL AND "PER_PAI_Country" IS NULL');
        $this->addSql('CREATE UNIQUE INDEX "UQ_PERSONA_CODIGO_EMPLEADO" ON "INV_PERSONA" ('
            .'CASE WHEN "PER_Employee_Code" IS NOT NULL THEN NVL("PER_PAI_Country", 0) END, UPPER(TRIM("PER_Employee_Code")))');
        $this->addSql('CREATE UNIQUE INDEX "UQ_PERSONA_DOCUMENTO" ON "INV_PERSONA" ("PER_National_Id_Hash")');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX "UQ_PERSONA_DOCUMENTO"');
        $this->addSql('DROP INDEX "UQ_PERSONA_CODIGO_EMPLEADO"');
        $this->addSql('DROP TRIGGER TRG_PER_COUNTRY');
        $this->addSql('ALTER TABLE "INV_PERSONA" DROP CONSTRAINT "CK_PERSONA_DOCUMENTO"');
        $this->addSql('ALTER TABLE "INV_PERSONA" DROP ("PER_Employee_Code", "PER_PAI_Country", "PER_National_Id_Country", "PER_National_Id_Enc", "PER_National_Id_Hash", "PER_National_Id_Hint")');
    }
}

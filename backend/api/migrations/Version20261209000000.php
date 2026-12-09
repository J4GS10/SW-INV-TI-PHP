<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Modalidad de trabajo de cada persona dentro de su sede: presencial, teletrabajo o híbrida. Una misma sede
 * (Guatemala) tiene personas en la oficina y en casa; la sede sigue siendo la misma para el alcance y la VPD.
 * Las personas que ya existen quedan como presenciales. Se puede repetir (MigracionOracle).
 */
final class Version20261209000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Modalidad de trabajo de la persona (presencial, teletrabajo o híbrida)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_PERSONA" ADD ("PER_Modalidad" VARCHAR2(12 CHAR) DEFAULT \'PRESENCIAL\' NOT NULL)');
        $this->addSql('ALTER TABLE "INV_PERSONA" ADD CONSTRAINT "CK_PERSONA_MODALIDAD" CHECK ("PER_Modalidad" IN (\'PRESENCIAL\', \'TELETRABAJO\', \'HIBRIDO\'))');
        $this->addSql('CREATE INDEX "IX_PERSONA_MODALIDAD" ON "INV_PERSONA" ("SED_Sede", "PER_Modalidad")');
        $this->addSql('COMMENT ON COLUMN "INV_PERSONA"."PER_Modalidad" IS \'Dónde trabaja dentro de su sede: PRESENCIAL (oficina), TELETRABAJO (casa) o HIBRIDO\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX "IX_PERSONA_MODALIDAD"');
        $this->addSql('ALTER TABLE "INV_PERSONA" DROP CONSTRAINT "CK_PERSONA_MODALIDAD"');
        $this->addSql('ALTER TABLE "INV_PERSONA" DROP COLUMN "PER_Modalidad"');
    }
}

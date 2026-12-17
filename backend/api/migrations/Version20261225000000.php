<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Correo de avisos de la cuenta, aparte del correo del empleado: varias cuentas pueden usar el mismo buzón. El del
 * empleado sigue siendo único porque es su identidad (Microsoft, Google, directorio).
 *
 * La cuenta raíz que creó la instalación no es de un empleado: se marca copiando su correo. Su persona no se toca; si
 * más adelante se registra al empleado dueño de ese correo, la cuenta se lo cede (App\Organizacion\AccountMailbox).
 */
final class Version20261225000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Correo de avisos de cada cuenta: puede repetirse entre cuentas';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_USUARIO" ADD ("USU_Notification_Email" VARCHAR2(150 CHAR))');
        $this->addSql("COMMENT ON COLUMN \"INV_USUARIO\".\"USU_Notification_Email\" IS 'Correo de avisos de la cuenta, puede repetirse; vacío = el del empleado'");
        $this->addSql('CREATE INDEX "IX_USUARIO_NOTIFICATION_EMAIL" ON "INV_USUARIO" (LOWER("USU_Notification_Email"))');
        $this->addSql('UPDATE "INV_USUARIO" u SET u."USU_Notification_Email" = (SELECT LOWER(TRIM(p."PER_Email_Corporativo")) FROM "INV_PERSONA" p WHERE p."PER_Persona" = u."PER_Persona") '
            .'WHERE u."USU_Rol" = \'SUPER_ADMIN\' AND u."USU_Notification_Email" IS NULL AND EXISTS (SELECT 1 FROM "INV_PERSONA" p JOIN "INV_DEPARTAMENTO" d ON d."DEP_Departamento" = p."DEP_Departamento" '
            .'WHERE p."PER_Persona" = u."PER_Persona" AND p."SED_Sede" IS NULL AND p."PER_AD_GUID" IS NULL AND d."DEP_Nombre" = \'SysAdmin\')');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX "IX_USUARIO_NOTIFICATION_EMAIL"');
        $this->addSql('ALTER TABLE "INV_USUARIO" DROP ("USU_Notification_Email")');
    }
}

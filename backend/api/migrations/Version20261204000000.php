<?php

declare(strict_types=1);

namespace Migraciones;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nombre del sistema configurable (2026-12-03): los correos, su asunto, la entrada de la aplicación autenticadora y el
 * remitente llevaban el nombre de un cliente escrito en el código. Ahora salen de SYS_Nombre_Sistema y de
 * SYS_Nombre_Empresa, que edita el SUPER_ADMIN en *Configuración* (App\Dominio\Marca). Vacía, se usa «Inventario TI».
 *
 * ADD de una columna que admite vacío: solo diccionario, no reescribe filas.
 */
final class Version20261204000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Nombre del sistema (SYS_Nombre_Sistema) en SYS_CONFIGURACION';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "SYS_CONFIGURACION" ADD ("SYS_Nombre_Sistema" VARCHAR2(60 CHAR))');
        $this->addSql("COMMENT ON COLUMN \"SYS_CONFIGURACION\".\"SYS_Nombre_Sistema\" IS 'Nombre con que el sistema firma correos, asuntos y la app autenticadora; vacío: Inventario TI'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "SYS_CONFIGURACION" DROP COLUMN "SYS_Nombre_Sistema"');
    }
}

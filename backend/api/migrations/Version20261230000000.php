<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * La sesión recuerda la huella de la llave del navegador que la abrió: una cookie copiada a otro equipo no la renueva
 * (App\Seguridad\SessionKeyProof). Las sesiones anteriores quedan sin llave y vencen solas.
 *
 * Una columna que admite nulos es solo de diccionario en Oracle 21c: no reescribe filas ni bloquea la tabla.
 */
final class Version20261230000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Huella de la llave del navegador en cada sesión';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "SYS_SESION" ADD ("SES_KEY_THUMBPRINT" VARCHAR2(43 CHAR))');
        $this->addSql("COMMENT ON COLUMN \"SYS_SESION\".\"SES_KEY_THUMBPRINT\" IS 'Huella (RFC 7638) de la llave del navegador; con ella, solo ese navegador renueva la sesión'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "SYS_SESION" DROP COLUMN "SES_KEY_THUMBPRINT"');
    }
}

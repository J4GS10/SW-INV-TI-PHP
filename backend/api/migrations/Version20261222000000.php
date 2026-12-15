<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * La sesión recuerda el refresh inmediatamente anterior: si la respuesta de una renovación se pierde (mala señal,
 * recarga), el mismo navegador puede repetirla unos segundos (AccesoCuenta::renovar) en vez de volver a entrar.
 *
 * Una columna que admite nulos es solo de diccionario en Oracle 21c: no reescribe filas ni bloquea la tabla.
 */
final class Version20261222000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Refresh anterior de cada sesión: repetir una renovación cuya respuesta se perdió';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "SYS_SESION" ADD ("SES_PREVIOUS_REFRESH_JTI" VARCHAR2(64 CHAR))');
        $this->addSql("COMMENT ON COLUMN \"SYS_SESION\".\"SES_PREVIOUS_REFRESH_JTI\" IS 'Refresh que se cambió por el vigente; solo ese puede repetir la renovación, dentro de la gracia'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "SYS_SESION" DROP COLUMN "SES_PREVIOUS_REFRESH_JTI"');
    }
}

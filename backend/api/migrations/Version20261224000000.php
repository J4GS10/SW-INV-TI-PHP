<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Las respuestas guardadas para los reintentos pasan a cifrarse (App\Http\Idempotencia). Las anteriores están en claro y
 * algunas llevan secretos del 2FA: se vacían. La clave queda como aplicada, así que un reintento tardío nunca repite la
 * operación; solo recibe la respuesta sin cuerpo.
 */
final class Version20261224000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Vacía las respuestas de reintento guardadas en claro; las nuevas se cifran';
    }

    public function isTransactional(): bool
    {
        // COMMENT es DDL: Oracle confirma implícitamente.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE "SYS_IDEMPOTENCY_KEY" SET "IDK_Response_Body" = NULL WHERE "IDK_Response_Body" IS NOT NULL');
        $this->addSql("COMMENT ON COLUMN \"SYS_IDEMPOTENCY_KEY\".\"IDK_Response_Body\" IS 'Respuesta de la operación, cifrada: {\"enc\": \"…\"}'");
    }

    public function down(Schema $schema): void
    {
        // Lo borrado eran respuestas de menos de 24 horas: no hay nada que devolver.
        $this->addSql('COMMENT ON COLUMN "SYS_IDEMPOTENCY_KEY"."IDK_Response_Body" IS \'\'');
    }
}

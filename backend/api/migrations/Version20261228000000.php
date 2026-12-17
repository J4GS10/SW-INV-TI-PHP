<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Funciones adicionales por cuenta: lo que el administrador del sistema le suma a su rol, de una lista cerrada
 * (App\Dominio\ExtraFunction). Solo se escriben en modo elevado (trg_account_function_identity).
 */
final class Version20261228000000 extends MigracionOracle
{
    private const string FUNCTIONS = "'VIEW_INVENTORY', 'EXPORT_REPORTS', 'REGISTER_EMPLOYEES', 'REGISTER_ASSETS', 'MANAGE_MODELS', 'MANAGE_LOCATIONS', 'MANAGE_CONSUMABLES', 'APPROVE_REQUESTS'";

    public function getDescription(): string
    {
        return 'Funciones adicionales por cuenta';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE SEC_ACCOUNT_FUNCTION (
            AFN_USU_ACCOUNT CHAR(32 BYTE) NOT NULL,
            AFN_FUNCTION VARCHAR2(30 CHAR) NOT NULL,
            AFN_USU_GRANTED_BY CHAR(32 BYTE) NOT NULL,
            AFN_GRANTED_AT TIMESTAMP(6) DEFAULT SYS_EXTRACT_UTC(SYSTIMESTAMP) NOT NULL,
            CONSTRAINT PK_ACCOUNT_FUNCTION PRIMARY KEY (AFN_USU_ACCOUNT, AFN_FUNCTION),
            CONSTRAINT FK_AFN_ACCOUNT FOREIGN KEY (AFN_USU_ACCOUNT) REFERENCES "INV_USUARIO" ("USU_Usuario"),
            CONSTRAINT FK_AFN_GRANTED_BY FOREIGN KEY (AFN_USU_GRANTED_BY) REFERENCES "INV_USUARIO" ("USU_Usuario"),
            CONSTRAINT CK_AFN_FUNCTION CHECK (AFN_FUNCTION IN ('.self::FUNCTIONS.')),
            CONSTRAINT CK_AFN_NOT_OWN CHECK (AFN_USU_ACCOUNT <> AFN_USU_GRANTED_BY)
        ) ORGANIZATION INDEX');
        $this->addSql('CREATE INDEX IX_AFN_GRANTED_BY ON SEC_ACCOUNT_FUNCTION (AFN_USU_GRANTED_BY)');
        $this->addSql("COMMENT ON TABLE SEC_ACCOUNT_FUNCTION IS 'Funciones que el administrador del sistema le suma al rol de una cuenta'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE SEC_ACCOUNT_FUNCTION');
    }
}

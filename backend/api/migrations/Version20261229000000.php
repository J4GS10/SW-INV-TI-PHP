<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Sello encadenado de la auditoría (App\Security\AuditSeal). Cada bloque resume los eventos de un intervalo y el sello
 * anterior, firmado con una clave que no está en la base: cambiar o borrar un evento deja el bloque sin coincidir.
 *
 * Se sella en diferido, por bloques, para no serializar las peticiones como haría un sello por evento.
 */
final class Version20261229000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Sello encadenado de la auditoría';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE SEC_AUDIT_SEAL (
            ASL_SEAL NUMBER(10) NOT NULL,
            ASL_FROM TIMESTAMP(6) NOT NULL,
            ASL_TO TIMESTAMP(6) NOT NULL,
            ASL_EVENTS NUMBER(10) NOT NULL,
            ASL_PREVIOUS_HASH VARCHAR2(64 CHAR) NOT NULL,
            ASL_HASH VARCHAR2(64 CHAR) NOT NULL,
            ASL_MAC VARCHAR2(64 CHAR) NOT NULL,
            ASL_STATUS VARCHAR2(10 CHAR) DEFAULT 'SEALED' NOT NULL,
            ASL_CREATED_AT TIMESTAMP(6) DEFAULT SYS_EXTRACT_UTC(SYSTIMESTAMP) NOT NULL,
            ASL_VERIFIED_AT TIMESTAMP(6),
            CONSTRAINT PK_AUDIT_SEAL PRIMARY KEY (ASL_SEAL),
            CONSTRAINT UK_ASL_FROM UNIQUE (ASL_FROM),
            CONSTRAINT CK_ASL_RANGE CHECK (ASL_TO > ASL_FROM),
            CONSTRAINT CK_ASL_STATUS CHECK (ASL_STATUS IN ('SEALED', 'BROKEN'))
        )");
        $this->addSql("COMMENT ON TABLE SEC_AUDIT_SEAL IS 'Sellos encadenados de INV_AUDITORIA_SISTEMA: un bloque alterado o borrado deja de coincidir'");
        $this->addSql("COMMENT ON COLUMN SEC_AUDIT_SEAL.ASL_MAC IS 'HMAC del resumen con HMAC_KEYS: quien solo controla la base no puede rehacerlo'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE SEC_AUDIT_SEAL');
    }
}

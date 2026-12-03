<?php

declare(strict_types=1);

namespace Migraciones;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Versión de fila en el ingreso a bodega (auditoría del 2026-12-02): la edición de un ingreso reemplaza sus
 * líneas completas, así que dos personas editando a la vez se pisaban sin aviso. Con ROW_VERSION (disparador
 * TRG_RV_PUR_GOODS_RECEIPT de la capa de seguridad) la edición que llega con una versión vieja se rechaza
 * con 412 RECORD_CHANGED_BY_ANOTHER_USER (App\Db\RowVersions).
 *
 * ADD con DEFAULT y NOT NULL es solo de diccionario en Oracle 21c: no reescribe filas ni bloquea la tabla.
 */
final class Version20261203000000 extends AbstractMigration
{
    /** Tablas que reciben ROW_VERSION aquí (App\Db\RowVersions::TABLES; lo comprueba RowVersionTest). */
    public const array VERSIONADAS = ['PUR_GOODS_RECEIPT'];

    public function getDescription(): string
    {
        return 'Versión de fila (ROW_VERSION) en PUR_GOODS_RECEIPT';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT ADD (ROW_VERSION NUMBER(12) DEFAULT 1 NOT NULL)');
        $this->addSql("COMMENT ON COLUMN PUR_GOODS_RECEIPT.ROW_VERSION IS 'Sube en cada cambio guardado (disparador TRG_RV_PUR_GOODS_RECEIPT); una edición con una versión anterior se rechaza'");
    }

    public function down(Schema $schema): void
    {
        // El disparador depende de la columna: sin ella quedaría inválido y rechazaría cada UPDATE.
        $this->addSql("BEGIN EXECUTE IMMEDIATE 'DROP TRIGGER \"TRG_RV_PUR_GOODS_RECEIPT\"'; EXCEPTION WHEN OTHERS THEN IF SQLCODE <> -4080 THEN RAISE; END IF; END;");
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT DROP COLUMN ROW_VERSION');
    }
}

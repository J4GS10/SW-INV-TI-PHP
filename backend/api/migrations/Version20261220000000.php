<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Los tipos de movimiento se editan como los demás catálogos: con ROW_VERSION (que sube el disparador TRG_RV_ de la capa
 * de seguridad), una edición con la versión que ya no es la vigente se rechaza y nadie pisa sin saberlo lo que otro guardó.
 *
 * ADD con DEFAULT y NOT NULL es solo de diccionario en Oracle 21c: no reescribe las filas ni bloquea la tabla.
 */
final class Version20261220000000 extends MigracionOracle
{
    /** Tablas que reciben ROW_VERSION aquí (App\Db\RowVersions::TABLES las cubre a todas). */
    public const array VERSIONADAS = ['INV_TIPO_MOVIMIENTO'];

    public function getDescription(): string
    {
        return 'Versión de fila (ROW_VERSION) en los tipos de movimiento: concurrencia optimista';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_TIPO_MOVIMIENTO" ADD ("ROW_VERSION" NUMBER(12) DEFAULT 1 NOT NULL)');
        $this->addSql("COMMENT ON COLUMN \"INV_TIPO_MOVIMIENTO\".\"ROW_VERSION\" IS 'Sube en cada cambio guardado (disparador TRG_RV_INV_TIPO_MOVIMIENTO); una edición con una versión anterior se rechaza'");
    }

    public function down(Schema $schema): void
    {
        // El disparador depende de la columna: sin ella quedaría inválido y rechazaría cada UPDATE.
        $this->addSql("BEGIN EXECUTE IMMEDIATE 'DROP TRIGGER \"TRG_RV_INV_TIPO_MOVIMIENTO\"'; EXCEPTION WHEN OTHERS THEN IF SQLCODE <> -4080 THEN RAISE; END IF; END;");
        $this->addSql('ALTER TABLE "INV_TIPO_MOVIMIENTO" DROP COLUMN "ROW_VERSION"');
    }
}

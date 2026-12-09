<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Reabrir un mes cerrado (decisión del 2026-12-09: lo hace un ADMIN_TI, con motivo). La foto del cierre no
 * se borra: queda marcada con quién la reabrió, cuándo y por qué, y el mes se puede volver a cerrar con una
 * foto nueva. Por eso la clave única pasa a valer solo para los cierres vigentes (los reabiertos no entran
 * al índice: todas sus columnas son NULL). Se puede repetir (MigracionOracle).
 */
final class Version20261210000000 extends MigracionOracle
{
    public function getDescription(): string
    {
        return 'Reapertura del cierre mensual con historial (quién, cuándo y motivo)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE TRC_MONTH_END_CLOSE ADD (MEC_Reopened_At TIMESTAMP(6), MEC_USU_Reopened_By CHAR(32), MEC_Reopen_Reason VARCHAR2(500 CHAR))');
        $this->addSql('ALTER TABLE TRC_MONTH_END_CLOSE ADD CONSTRAINT FK_TRC_MONTH_END_CLOSE_Reopener FOREIGN KEY (MEC_USU_Reopened_By) REFERENCES "INV_USUARIO" ("USU_Usuario")');
        $this->addSql('ALTER TABLE TRC_MONTH_END_CLOSE ADD CONSTRAINT CK_TRC_MONTH_END_CLOSE_Reopen CHECK ('
            .'(MEC_Reopened_At IS NULL AND MEC_USU_Reopened_By IS NULL AND MEC_Reopen_Reason IS NULL) '
            .'OR (MEC_Reopened_At IS NOT NULL AND MEC_USU_Reopened_By IS NOT NULL AND MEC_Reopen_Reason IS NOT NULL))');
        $this->addSql('CREATE INDEX IDX_TRC_MONTH_END_CLOSE_Reopener ON TRC_MONTH_END_CLOSE (MEC_USU_Reopened_By)');
        $this->addSql('DROP INDEX UIX_TRC_MONTH_END_CLOSE_Period');
        $this->addSql('CREATE UNIQUE INDEX UIX_TRC_MONTH_END_CLOSE_Open ON TRC_MONTH_END_CLOSE ('
            .'CASE WHEN MEC_Reopened_At IS NULL THEN MEC_Year END, '
            .'CASE WHEN MEC_Reopened_At IS NULL THEN MEC_Month END, '
            .'CASE WHEN MEC_Reopened_At IS NULL THEN NVL(MEC_SED_Site, 0) END)');
        $this->addSql("COMMENT ON COLUMN TRC_MONTH_END_CLOSE.MEC_Reopened_At IS 'Reapertura: la foto se conserva y el mes se puede volver a cerrar'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM TRC_MONTH_END_CLOSE WHERE MEC_Reopened_At IS NOT NULL');
        $this->addSql('DROP INDEX UIX_TRC_MONTH_END_CLOSE_Open');
        $this->addSql('CREATE UNIQUE INDEX UIX_TRC_MONTH_END_CLOSE_Period ON TRC_MONTH_END_CLOSE (MEC_Year, MEC_Month, NVL(MEC_SED_Site, 0))');
        $this->addSql('DROP INDEX IDX_TRC_MONTH_END_CLOSE_Reopener');
        $this->addSql('ALTER TABLE TRC_MONTH_END_CLOSE DROP CONSTRAINT CK_TRC_MONTH_END_CLOSE_Reopen');
        $this->addSql('ALTER TABLE TRC_MONTH_END_CLOSE DROP CONSTRAINT FK_TRC_MONTH_END_CLOSE_Reopener');
        $this->addSql('ALTER TABLE TRC_MONTH_END_CLOSE DROP (MEC_Reopened_At, MEC_USU_Reopened_By, MEC_Reopen_Reason)');
    }
}

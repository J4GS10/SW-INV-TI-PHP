<?php

declare(strict_types=1);

namespace Migraciones;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Evidencias por movimiento: un adjunto (foto, acta firmada, reporte…) puede pertenecer a un evento del
 * kardex, así cualquier movimiento de la trazabilidad lleva sus propios archivos. Es un dueño más del
 * adjunto (sigue habiendo exactamente uno). El sello encadenado del kardex no cambia: el evento no se toca.
 */
final class Version20261201000000 extends AbstractMigration
{
    private const string DUENOS_ANTES = 'CASE WHEN "ACT_Activo" IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN "OCO_Orden" IS NOT NULL THEN 1 ELSE 0 END '
        .'+ CASE WHEN "LIC_Licencia" IS NOT NULL THEN 1 ELSE 0 END + CASE WHEN "GRC_Goods_Receipt" IS NOT NULL THEN 1 ELSE 0 END';

    public function getDescription(): string
    {
        return 'Adjuntos de un evento del kardex (evidencias de cada movimiento)';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "INV_ADJUNTO" ADD ("KDX_Evento" NUMBER(19,0))');
        $this->addSql('ALTER TABLE "INV_ADJUNTO" ADD CONSTRAINT "FK_ADJUNTO_KARDEX" FOREIGN KEY ("KDX_Evento") REFERENCES "INV_KARDEX" ("KDX_Evento")');
        $this->addSql('CREATE INDEX "IDX_ADJUNTO_KARDEX" ON "INV_ADJUNTO" ("KDX_Evento")');
        $this->addSql('ALTER TABLE "INV_ADJUNTO" DROP CONSTRAINT "CK_ADJUNTO_UN_SOLO_DUENO"');
        $this->addSql('ALTER TABLE "INV_ADJUNTO" ADD CONSTRAINT "CK_ADJUNTO_UN_SOLO_DUENO" CHECK (('.self::DUENOS_ANTES
            .' + CASE WHEN "KDX_Evento" IS NOT NULL THEN 1 ELSE 0 END) = 1)');
        $this->addSql("COMMENT ON COLUMN \"INV_ADJUNTO\".\"KDX_Evento\" IS 'Evento del kardex al que pertenece la evidencia (foto, acta firmada, reporte)'");
    }

    public function down(Schema $schema): void
    {
        // Las evidencias de movimientos no caben en el esquema anterior: antes de perderlas, se detiene.
        $evidencias = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM "INV_ADJUNTO" WHERE "KDX_Evento" IS NOT NULL');
        $this->abortIf($evidencias > 0, "Hay {$evidencias} evidencias de movimientos: muévalas o archívelas antes de revertir.");
        $this->addSql('ALTER TABLE "INV_ADJUNTO" DROP CONSTRAINT "CK_ADJUNTO_UN_SOLO_DUENO"');
        $this->addSql('ALTER TABLE "INV_ADJUNTO" ADD CONSTRAINT "CK_ADJUNTO_UN_SOLO_DUENO" CHECK (('.self::DUENOS_ANTES.') = 1)');
        $this->addSql('DROP INDEX "IDX_ADJUNTO_KARDEX"');
        $this->addSql('ALTER TABLE "INV_ADJUNTO" DROP CONSTRAINT "FK_ADJUNTO_KARDEX"');
        $this->addSql('ALTER TABLE "INV_ADJUNTO" DROP COLUMN "KDX_Evento"');
    }
}

<?php

declare(strict_types=1);

namespace Migraciones;

use App\Esquema\MigracionOracle;
use Doctrine\DBAL\Schema\Schema;

/**
 * Origen del ingreso y código de orden de compra (decisiones del 2026-12-09 y 2026-12-10).
 *
 * - Las órdenes de compra se llevan por correo: el ingreso guarda solo su código (OC + país ISO + año de dos
 *   dígitos + 4 dígitos, OCGT260007). Una orden puede llegar en varias entregas, así que el código se repite.
 * - Cada ingreso tiene un origen (compra, caja chica, donación, garantía…), un catálogo ampliable donde cada
 *   origen dice qué exige: orden, factura, proveedor, activo reemplazado, adjunto o donante, si tiene valor
 *   contable y con qué condición entra el equipo.
 * - El país de la sede da la moneda local (Perú: PEN). USD y CHF siguen disponibles en todas.
 * - Condición del activo (nuevo, usado, reacondicionado), catálogo ampliable.
 *
 * Se puede repetir (MigracionOracle).
 */
final class Version20261214000000 extends MigracionOracle
{
    /** Traen ROW_VERSION en su CREATE TABLE (App\Db\RowVersions). */
    public const array VERSIONADAS = ['INV_CONDICION_ACTIVO', 'INV_ORIGEN_INGRESO'];

    private const string CURRENCIES = "'GTQ', 'USD', 'CHF', 'PEN'";
    private const string OLD_CURRENCIES = "'GTQ', 'USD', 'CHF'";

    /** Código => [nombre, descripción, orden]. */
    private const array CONDITIONS = [
        'NUEVO' => ['Nuevo', 'Sin uso previo, de fábrica.', 10],
        'USADO' => ['Usado', 'Con uso previo: donaciones, traslados o equipos de segunda mano.', 20],
        'REACONDICIONADO' => ['Reacondicionado', 'Reparado o restaurado por el fabricante o un proveedor.', 30],
    ];

    /**
     * Código => [nombre, descripción, orden, orden de compra, factura, proveedor, valor contable, reemplazo, adjunto,
     * donante, condición].
     */
    private const array ORIGINS = [
        'COMPRA' => ['Compra con orden', 'Compra normal gestionada por correo con su código de orden de compra.', 10, 1, 1, 1, 1, 0, 0, 0, 'NUEVO'],
        'CAJA_CHICA' => ['Caja chica', 'Compra menor sin orden de compra, con su factura.', 20, 0, 1, 1, 1, 0, 0, 0, 'NUEVO'],
        'DONACION' => ['Donación', 'Equipo donado: sin orden ni factura; se anota quién lo dio y se adjunta el acta.', 30, 0, 0, 0, 0, 0, 1, 1, 'USADO'],
        'GARANTIA' => ['Garantía o reposición', 'El proveedor reemplaza un equipo: se indica el equipo que sale.', 40, 0, 0, 1, 0, 1, 0, 0, 'NUEVO'],
    ];

    public function getDescription(): string
    {
        return 'Origen del ingreso, código de orden de compra, moneda por país y condición del activo';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // Moneda local de cada país; la sede la toma de su país.
        $this->addSql('ALTER TABLE "INV_PAIS" ADD ("PAI_Moneda" VARCHAR2(3))');
        $this->addSql('ALTER TABLE "INV_PAIS" ADD CONSTRAINT "CK_PAIS_MONEDA" CHECK ("PAI_Moneda" IS NULL OR "PAI_Moneda" IN ('.self::CURRENCIES.'))');
        $this->addSql('UPDATE "INV_PAIS" SET "PAI_Codigo_ISO" = UPPER(TRIM("PAI_Codigo_ISO"))');
        $this->addSql("UPDATE \"INV_PAIS\" SET \"PAI_Moneda\" = 'GTQ' WHERE \"PAI_Codigo_ISO\" = 'GT' AND \"PAI_Moneda\" IS NULL");
        $this->addSql("INSERT INTO \"INV_PAIS\" (\"PAI_Nombre\", \"PAI_Codigo_ISO\", \"PAI_Moneda\") SELECT 'Perú', 'PE', 'PEN' FROM dual "
            ."WHERE NOT EXISTS (SELECT 1 FROM \"INV_PAIS\" WHERE \"PAI_Codigo_ISO\" = 'PE')");
        $this->addSql("UPDATE \"INV_PAIS\" SET \"PAI_Moneda\" = 'PEN' WHERE \"PAI_Codigo_ISO\" = 'PE' AND \"PAI_Moneda\" IS NULL");
        $this->addSql("COMMENT ON COLUMN \"INV_PAIS\".\"PAI_Moneda\" IS 'Moneda local (ISO 4217); USD y CHF se admiten además en todas las sedes'");
        foreach ([['INV_ACTIVO', 'CK_ACTIVO_MONEDA_VALIDA', '"ACT_Moneda"'], ['INV_MANTENIMIENTO', 'CK_MANTENIMIENTO_MONEDA_VALIDA', '"MAN_Moneda"'],
            ['PUR_GOODS_RECEIPT', 'CK_PUR_GOODS_RECEIPT_CURRENCY', 'GRC_Currency']] as [$table, $check, $column]) {
            $this->addSql("ALTER TABLE \"{$table}\" DROP CONSTRAINT \"{$check}\"");
            $this->addSql("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"{$check}\" CHECK ({$column} IN (".self::CURRENCIES.'))');
        }

        $this->catalogTable('INV_CONDICION_ACTIVO', 'CAC', 'CAC_Condicion', '');
        foreach (self::CONDITIONS as $code => [$name, $description, $order]) {
            $this->addSql('INSERT INTO "INV_CONDICION_ACTIVO" ("CAC_Nombre", "CAC_Codigo", "CAC_Descripcion", "CAC_Orden") SELECT :n, :c, :d, :o FROM dual '
                .'WHERE NOT EXISTS (SELECT 1 FROM "INV_CONDICION_ACTIVO" WHERE "CAC_Codigo" = :c)', ['n' => $name, 'c' => $code, 'd' => $description, 'o' => $order]);
        }
        $this->addSql("COMMENT ON TABLE \"INV_CONDICION_ACTIVO\" IS 'Condición con que entra un activo: nuevo, usado, reacondicionado'");
        $this->addSql('ALTER TABLE "INV_ACTIVO" ADD ("CAC_Condicion" NUMBER)');
        $this->addSql('ALTER TABLE "INV_ACTIVO" ADD CONSTRAINT "FK_ACTIVO_CONDICION" FOREIGN KEY ("CAC_Condicion") REFERENCES "INV_CONDICION_ACTIVO" ("CAC_Condicion")');
        $this->addSql('CREATE INDEX "IDX_ACTIVO_CONDICION" ON "INV_ACTIVO" ("CAC_Condicion")');

        $flags = '';
        foreach (['Exige_Orden', 'Exige_Factura', 'Exige_Proveedor', 'Valor_Contable', 'Exige_Reemplazo', 'Exige_Adjunto', 'Exige_Donante'] as $flag) {
            $flags .= ", \"OIN_{$flag}\" NUMBER(1) DEFAULT 0 NOT NULL CONSTRAINT \"CK_ORIGEN_INGRESO_{$flag}\" CHECK (\"OIN_{$flag}\" IN (0, 1))";
        }
        $this->catalogTable('INV_ORIGEN_INGRESO', 'OIN', 'OIN_Origen', $flags.', "CAC_Condicion" NUMBER');
        $this->addSql('ALTER TABLE "INV_ORIGEN_INGRESO" ADD CONSTRAINT "FK_ORIGEN_INGRESO_CONDICION" FOREIGN KEY ("CAC_Condicion") REFERENCES "INV_CONDICION_ACTIVO" ("CAC_Condicion")');
        $this->addSql('CREATE INDEX "IDX_ORIGEN_INGRESO_CONDICION" ON "INV_ORIGEN_INGRESO" ("CAC_Condicion")');
        foreach (self::ORIGINS as $code => [$name, $description, $order, $po, $invoice, $supplier, $value, $replaced, $attachment, $donor, $condition]) {
            $this->addSql('INSERT INTO "INV_ORIGEN_INGRESO" ("OIN_Nombre", "OIN_Codigo", "OIN_Descripcion", "OIN_Orden", "OIN_Exige_Orden", "OIN_Exige_Factura", '
                .'"OIN_Exige_Proveedor", "OIN_Valor_Contable", "OIN_Exige_Reemplazo", "OIN_Exige_Adjunto", "OIN_Exige_Donante", "CAC_Condicion") '
                .'SELECT :n, :c, :d, :o, :po, :inv, :sup, :val, :rep, :adj, :don, (SELECT "CAC_Condicion" FROM "INV_CONDICION_ACTIVO" WHERE "CAC_Codigo" = :cond) FROM dual '
                .'WHERE NOT EXISTS (SELECT 1 FROM "INV_ORIGEN_INGRESO" WHERE "OIN_Codigo" = :c)',
                ['n' => $name, 'c' => $code, 'd' => $description, 'o' => $order, 'po' => $po, 'inv' => $invoice, 'sup' => $supplier, 'val' => $value,
                    'rep' => $replaced, 'adj' => $attachment, 'don' => $donor, 'cond' => $condition]);
        }
        $this->addSql("COMMENT ON TABLE \"INV_ORIGEN_INGRESO\" IS 'De dónde viene un ingreso a bodega y qué exige cada origen'");

        // El ingreso: su origen, el código de la orden del correo, el donante y el equipo que reemplaza.
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT ADD (GRC_OIN_ORIGIN NUMBER, GRC_PURCHASE_ORDER VARCHAR2(10), GRC_DONOR VARCHAR2(200 CHAR), GRC_ACT_REPLACED_ASSET CHAR(32))');
        $this->addSql("UPDATE PUR_GOODS_RECEIPT SET GRC_OIN_ORIGIN = (SELECT \"OIN_Origen\" FROM \"INV_ORIGEN_INGRESO\" WHERE \"OIN_Codigo\" = 'COMPRA') WHERE GRC_OIN_ORIGIN IS NULL");
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT MODIFY (GRC_OIN_ORIGIN NOT NULL)');
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT MODIFY (GRC_PRV_SUPPLIER NULL, GRC_DOCUMENT_NUMBER NULL)');
        // La factura no se repite por proveedor; sin factura (donación, garantía) no hay nada que comparar.
        $this->addSql('DROP INDEX UIX_PUR_GOODS_RECEIPT_Document');
        $this->addSql("CREATE UNIQUE INDEX UIX_PUR_GOODS_RECEIPT_Document ON PUR_GOODS_RECEIPT (
            CASE WHEN GRC_STATUS <> 'CANCELLED' AND GRC_DOCUMENT_NUMBER IS NOT NULL THEN GRC_PRV_SUPPLIER END,
            CASE WHEN GRC_STATUS <> 'CANCELLED' AND GRC_PRV_SUPPLIER IS NOT NULL THEN UPPER(TRIM(GRC_DOCUMENT_NUMBER)) END)");
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT ADD CONSTRAINT FK_PUR_GOODS_RECEIPT_Origin FOREIGN KEY (GRC_OIN_ORIGIN) REFERENCES "INV_ORIGEN_INGRESO" ("OIN_Origen")');
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT ADD CONSTRAINT FK_PUR_GOODS_RECEIPT_Replaced FOREIGN KEY (GRC_ACT_REPLACED_ASSET) REFERENCES "INV_ACTIVO" ("ACT_Activo")');
        $this->addSql("ALTER TABLE PUR_GOODS_RECEIPT ADD CONSTRAINT CK_PUR_GOODS_RECEIPT_Order CHECK (GRC_PURCHASE_ORDER IS NULL OR REGEXP_LIKE(GRC_PURCHASE_ORDER, '^OC[A-Z]{2}[0-9]{6}$'))");
        foreach (['Origin' => 'GRC_OIN_ORIGIN', 'Order' => 'GRC_PURCHASE_ORDER', 'Replaced' => 'GRC_ACT_REPLACED_ASSET'] as $name => $column) {
            $this->addSql("CREATE INDEX IDX_PUR_GOODS_RECEIPT_{$name} ON PUR_GOODS_RECEIPT ({$column})");
        }
        $this->addSql("COMMENT ON COLUMN PUR_GOODS_RECEIPT.GRC_PURCHASE_ORDER IS 'Código de la orden de compra del correo (OCGT260007); una orden puede llegar en varios ingresos'");
        $this->addSql("COMMENT ON COLUMN PUR_GOODS_RECEIPT.GRC_DONOR IS 'Quién dio el equipo, cuando el origen lo exige (donación)'");
        $this->addSql("COMMENT ON COLUMN PUR_GOODS_RECEIPT.GRC_ACT_REPLACED_ASSET IS 'Equipo que sale por garantía o reposición; al confirmar se pide su baja'");
    }

    public function down(Schema $schema): void
    {
        $sinProveedor = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM PUR_GOODS_RECEIPT WHERE GRC_PRV_SUPPLIER IS NULL OR GRC_DOCUMENT_NUMBER IS NULL');
        $this->abortIf($sinProveedor > 0, "Hay {$sinProveedor} ingresos sin proveedor o sin factura: no caben en el esquema anterior.");
        $soles = (int) $this->connection->fetchOne("SELECT (SELECT COUNT(*) FROM \"INV_ACTIVO\" WHERE \"ACT_Moneda\" = 'PEN') + (SELECT COUNT(*) FROM \"INV_MANTENIMIENTO\" WHERE \"MAN_Moneda\" = 'PEN') "
            ."+ (SELECT COUNT(*) FROM PUR_GOODS_RECEIPT WHERE GRC_CURRENCY = 'PEN') FROM dual");
        $this->abortIf($soles > 0, "Hay {$soles} registros en soles (PEN): no caben en el esquema anterior.");
        $this->addSql('DROP INDEX UIX_PUR_GOODS_RECEIPT_Document');
        $this->addSql("CREATE UNIQUE INDEX UIX_PUR_GOODS_RECEIPT_Document ON PUR_GOODS_RECEIPT (
            CASE WHEN GRC_STATUS <> 'CANCELLED' THEN GRC_PRV_SUPPLIER END,
            CASE WHEN GRC_STATUS <> 'CANCELLED' THEN UPPER(TRIM(GRC_DOCUMENT_NUMBER)) END)");
        foreach (['Origin', 'Order', 'Replaced'] as $name) {
            $this->addSql("DROP INDEX IDX_PUR_GOODS_RECEIPT_{$name}");
        }
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT DROP CONSTRAINT CK_PUR_GOODS_RECEIPT_Order');
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT DROP CONSTRAINT FK_PUR_GOODS_RECEIPT_Replaced');
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT DROP CONSTRAINT FK_PUR_GOODS_RECEIPT_Origin');
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT MODIFY (GRC_PRV_SUPPLIER NOT NULL, GRC_DOCUMENT_NUMBER NOT NULL)');
        $this->addSql('ALTER TABLE PUR_GOODS_RECEIPT DROP (GRC_OIN_ORIGIN, GRC_PURCHASE_ORDER, GRC_DONOR, GRC_ACT_REPLACED_ASSET)');
        $this->addSql('DROP TABLE "INV_ORIGEN_INGRESO" PURGE');
        $this->addSql('DROP INDEX "IDX_ACTIVO_CONDICION"');
        $this->addSql('ALTER TABLE "INV_ACTIVO" DROP CONSTRAINT "FK_ACTIVO_CONDICION"');
        $this->addSql('ALTER TABLE "INV_ACTIVO" DROP ("CAC_Condicion")');
        $this->addSql('DROP TABLE "INV_CONDICION_ACTIVO" PURGE');
        foreach ([['INV_ACTIVO', 'CK_ACTIVO_MONEDA_VALIDA', '"ACT_Moneda"'], ['INV_MANTENIMIENTO', 'CK_MANTENIMIENTO_MONEDA_VALIDA', '"MAN_Moneda"'],
            ['PUR_GOODS_RECEIPT', 'CK_PUR_GOODS_RECEIPT_CURRENCY', 'GRC_Currency']] as [$table, $check, $column]) {
            $this->addSql("ALTER TABLE \"{$table}\" DROP CONSTRAINT \"{$check}\"");
            $this->addSql("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"{$check}\" CHECK ({$column} IN (".self::OLD_CURRENCIES.'))');
        }
        $this->addSql('ALTER TABLE "INV_PAIS" DROP CONSTRAINT "CK_PAIS_MONEDA"');
        $this->addSql('ALTER TABLE "INV_PAIS" DROP ("PAI_Moneda")');
    }

    /** A standard catalog (App\Catalogo\CatalogoGenerico): name, code, description, order, active and merge columns. */
    private function catalogTable(string $table, string $prefix, string $key, string $extra): void
    {
        $this->addSql("CREATE TABLE \"{$table}\" (
            \"{$key}\" NUMBER GENERATED BY DEFAULT AS IDENTITY (START WITH 1 INCREMENT BY 1 NOCYCLE CACHE 20) NOT NULL,
            \"{$prefix}_Nombre\" VARCHAR2(100 CHAR) NOT NULL,
            \"{$prefix}_Codigo\" VARCHAR2(40 CHAR) NOT NULL,
            \"{$prefix}_Descripcion\" VARCHAR2(255 CHAR),
            \"{$prefix}_Orden\" NUMBER DEFAULT 0 NOT NULL,
            \"{$prefix}_Activo\" NUMBER(1) DEFAULT 1 NOT NULL,
            \"{$prefix}_Fusionado_En\" NUMBER,
            \"{$prefix}_Fusionado_Fecha\" TIMESTAMP(6),
            ROW_VERSION NUMBER(12) DEFAULT 1 NOT NULL{$extra},
            CONSTRAINT \"PK_{$table}\" PRIMARY KEY (\"{$key}\"),
            CONSTRAINT \"UQ_{$table}_CODIGO\" UNIQUE (\"{$prefix}_Codigo\"),
            CONSTRAINT \"CK_{$table}_ACTIVO\" CHECK (\"{$prefix}_Activo\" IN (0, 1))
        )");
        $this->addSql("ALTER TABLE \"{$table}\" ADD CONSTRAINT \"FK_{$table}_FUSION\" FOREIGN KEY (\"{$prefix}_Fusionado_En\") REFERENCES \"{$table}\" (\"{$key}\")");
        $this->addSql("CREATE INDEX \"IDX_{$table}_FUSION\" ON \"{$table}\" (\"{$prefix}_Fusionado_En\")");
        // El nombre no se repite entre los vigentes, aunque cambie una mayúscula o un espacio.
        $this->addSql("CREATE UNIQUE INDEX \"UIX_{$table}_NOMBRE\" ON \"{$table}\" (CASE WHEN \"{$prefix}_Activo\" = 1 THEN LOWER(TRIM(\"{$prefix}_Nombre\")) END)");
    }
}

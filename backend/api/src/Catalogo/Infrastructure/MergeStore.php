<?php

declare(strict_types=1);

namespace App\Catalogo\Infrastructure;

use Doctrine\DBAL\Connection;

/**
 * What merging two records needs to know beyond moving references (App\Catalogo\Infrastructure\CatalogoStore):
 * the rows locked, what both already have and what would break a unique index. Table and column names come from the code.
 */
final readonly class MergeStore
{
    /** Rows of a model that the other one may already have: table => [model column, what must not repeat]. */
    private const array MODEL_ROWS = [
        'CAT_MODEL_SPECIFICATION' => ['MSP_MOD_MODEL', 'MSP_TES_SPECIFICATION_TYPE'],
        'INV_CONSUMIBLE_COMPATIBLE' => ['MOD_Modelo', 'CON_Consumible'],
    ];

    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, mixed>|null */
    public function row(string $table, string $key, int $id): ?array
    {
        $row = $this->connection->fetchAssociative("SELECT t.* FROM \"{$table}\" t WHERE t.\"{$key}\" = :id", ['id' => $id]);

        return false === $row ? null : $row;
    }

    /** Both rows, always in the same order: two crossed merges wait for each other instead of deadlocking. */
    public function lock(string $table, string $key, int $one, int $other): void
    {
        foreach ([min($one, $other), max($one, $other)] as $id) {
            $this->connection->fetchOne("SELECT 1 FROM \"{$table}\" WHERE \"{$key}\" = :id FOR UPDATE", ['id' => $id]);
        }
    }

    /** @return list<array{name: string, from: string, into: string}> the purchase documents registered with both suppliers, with the code of each receipt */
    public function repeatedReceipts(int $from, int $into): array
    {
        return self::pairs($this->connection->fetchAllNumeric("SELECT a.GRC_DOCUMENT_NUMBER, a.GRC_CODE, b.GRC_CODE FROM PUR_GOODS_RECEIPT a
            JOIN PUR_GOODS_RECEIPT b ON UPPER(TRIM(b.GRC_DOCUMENT_NUMBER)) = UPPER(TRIM(a.GRC_DOCUMENT_NUMBER))
            WHERE a.GRC_PRV_SUPPLIER = :f AND b.GRC_PRV_SUPPLIER = :i AND a.GRC_STATUS <> 'CANCELLED' AND b.GRC_STATUS <> 'CANCELLED'
            ORDER BY a.GRC_DOCUMENT_NUMBER", ['f' => $from, 'i' => $into]));
    }

    /** @return list<array{name: string, from: string, into: string}> the serial numbers both brands have, with the code of each asset */
    public function repeatedSerials(int $fromBrand, int $intoBrand): array
    {
        return self::pairs($this->connection->fetchAllNumeric('SELECT a."ACT_Serie_Fabricante", a."ACT_Codigo_Interno", b."ACT_Codigo_Interno" FROM "INV_ACTIVO" a
            JOIN "INV_ACTIVO" b ON LOWER(TRIM(b."ACT_Serie_Fabricante")) = LOWER(TRIM(a."ACT_Serie_Fabricante"))
            WHERE a."ACT_MAR_Brand" = :f AND b."ACT_MAR_Brand" = :i ORDER BY a."ACT_Serie_Fabricante"', ['f' => $fromBrand, 'i' => $intoBrand]));
    }

    /** @return list<array{name: string, from: string, into: string}> the factory values both models have */
    public function sharedDefaults(int $from, int $into): array
    {
        return self::pairs($this->connection->fetchAllNumeric('SELECT t."TES_Nombre", a.MSP_DEFAULT_VALUE, b.MSP_DEFAULT_VALUE FROM CAT_MODEL_SPECIFICATION a
            JOIN CAT_MODEL_SPECIFICATION b ON b.MSP_TES_SPECIFICATION_TYPE = a.MSP_TES_SPECIFICATION_TYPE
            JOIN "INV_TIPO_ESPECIFICACION" t ON t."TES_Tipo_Especificacion" = a.MSP_TES_SPECIFICATION_TYPE
            WHERE a.MSP_MOD_MODEL = :f AND b.MSP_MOD_MODEL = :i ORDER BY t."TES_Nombre"', ['f' => $from, 'i' => $into]));
    }

    /** How many rows of `$table` the first model has and the second one already had (0 for any other table). */
    public function sharedModelRows(string $table, int $from, int $into): int
    {
        return isset(self::MODEL_ROWS[$table]) ? (int) $this->connection->fetchOne('SELECT COUNT(*) '.self::sharedRows($table), ['f' => $from, 'i' => $into]) : 0;
    }

    /** The target keeps its own: what the absorbed model repeats is removed before moving the rest. */
    public function dropSharedModelRows(int $from, int $into): void
    {
        foreach (array_keys(self::MODEL_ROWS) as $table) {
            $this->connection->executeStatement('DELETE '.self::sharedRows($table), ['f' => $from, 'i' => $into]);
        }
    }

    /** The name of a referenced record. */
    public function name(string $table, string $key, string $name, int $id): ?string
    {
        $text = $this->connection->fetchOne("SELECT \"{$name}\" FROM \"{$table}\" WHERE \"{$key}\" = :id", ['id' => $id]);

        return false === $text || null === $text ? null : (string) $text;
    }

    private static function sharedRows(string $table): string
    {
        [$model, $what] = self::MODEL_ROWS[$table];

        return "FROM \"{$table}\" a WHERE a.\"{$model}\" = :f AND EXISTS (SELECT 1 FROM \"{$table}\" b WHERE b.\"{$model}\" = :i AND b.\"{$what}\" = a.\"{$what}\")";
    }

    /**
     * @param list<list<mixed>> $rows
     *
     * @return list<array{name: string, from: string, into: string}>
     */
    private static function pairs(array $rows): array
    {
        return array_map(static fn (array $r): array => ['name' => (string) $r[0], 'from' => (string) $r[1], 'into' => (string) $r[2]], $rows);
    }
}

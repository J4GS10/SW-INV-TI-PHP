<?php

declare(strict_types=1);

namespace App\Components\Infrastructure;

use Doctrine\DBAL\Connection;

/** The component catalog (CAT_COMPONENT) and the asset values that point to it: all their SQL lives here. */
final readonly class ComponentRepository
{
    private const string COLUMNS = 'c.CMP_COMPONENT, c.CMP_TES_SPECIFICATION_TYPE, c.CMP_MANUFACTURER, c.CMP_FAMILY, c.CMP_GENERATION, c.CMP_MODEL,
        c.CMP_NAME, c.CMP_KEY, c.CMP_ACTIVE, c.CMP_MERGED_INTO, c.ROW_VERSION, t."TES_Nombre" AS SPEC_NAME,
        (SELECT COUNT(*) FROM "INV_ESPECIFICACION" e WHERE e."ESP_CMP_Component" = c.CMP_COMPONENT) AS ASSETS,
        (SELECT COUNT(*) FROM CAT_MODEL_SPECIFICATION m WHERE m.MSP_CMP_COMPONENT = c.CMP_COMPONENT) AS MODELS';

    public function __construct(private Connection $connection)
    {
    }

    /** @return list<array<string, mixed>> the specification types kept as a catalog, with how many active components each has */
    public function catalogTypes(): array
    {
        return $this->connection->fetchAllAssociative('SELECT t."TES_Tipo_Especificacion" AS ID, t."TES_Nombre" AS NAME,
                (SELECT COUNT(*) FROM CAT_COMPONENT c WHERE c.CMP_TES_SPECIFICATION_TYPE = t."TES_Tipo_Especificacion" AND c.CMP_ACTIVE = 1) AS ACTIVE
            FROM "INV_TIPO_ESPECIFICACION" t WHERE t."TES_Data_Type" = \'CATALOG\' ORDER BY t."TES_Nombre"');
    }

    public function isCatalogType(int $specification): bool
    {
        return 'CATALOG' === $this->connection->fetchOne('SELECT "TES_Data_Type" FROM "INV_TIPO_ESPECIFICACION" WHERE "TES_Tipo_Especificacion" = :t', ['t' => $specification]);
    }

    /** @return list<array<string, mixed>> */
    public function all(?int $specification, bool $inactive): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (null !== $specification) {
            $where[] = 'c.CMP_TES_SPECIFICATION_TYPE = :t';
            $params['t'] = $specification;
        }
        if (!$inactive) {
            $where[] = 'c.CMP_ACTIVE = 1';
        }

        return $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.' FROM CAT_COMPONENT c
            JOIN "INV_TIPO_ESPECIFICACION" t ON t."TES_Tipo_Especificacion" = c.CMP_TES_SPECIFICATION_TYPE
            WHERE '.implode(' AND ', $where).' ORDER BY t."TES_Nombre", c.CMP_MANUFACTURER, c.CMP_FAMILY, c.CMP_GENERATION NULLS FIRST, c.CMP_MODEL NULLS FIRST', $params);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM CAT_COMPONENT c
            JOIN "INV_TIPO_ESPECIFICACION" t ON t."TES_Tipo_Especificacion" = c.CMP_TES_SPECIFICATION_TYPE WHERE c.CMP_COMPONENT = :id', ['id' => $id]);

        return false === $row ? null : $row;
    }

    /** Locks the row for an edit or a merge; false if it does not exist. */
    public function lock(int $id): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM CAT_COMPONENT WHERE CMP_COMPONENT = :id FOR UPDATE', ['id' => $id]);
    }

    /** The component with that key in the type, the active one first (an inactive one may share it). */
    public function idByKey(int $specification, string $key, ?int $except = null): ?int
    {
        $id = $this->connection->fetchOne('SELECT CMP_COMPONENT FROM CAT_COMPONENT WHERE CMP_TES_SPECIFICATION_TYPE = :t AND CMP_KEY = :k
            AND CMP_COMPONENT <> NVL(:x, -1) ORDER BY CMP_ACTIVE DESC, CMP_COMPONENT FETCH FIRST 1 ROWS ONLY', ['t' => $specification, 'k' => $key, 'x' => $except]);

        return false === $id ? null : (int) $id;
    }

    /** @return list<string> how each maker is already written, in every type (Intel makes processors and graphics) */
    public function makers(): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT DISTINCT CMP_MANUFACTURER FROM CAT_COMPONENT WHERE CMP_ACTIVE = 1'));
    }

    /** @return list<string> how the families of a type are already written */
    public function families(int $specification): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT DISTINCT CMP_FAMILY FROM CAT_COMPONENT WHERE CMP_TES_SPECIFICATION_TYPE = :t AND CMP_ACTIVE = 1', ['t' => $specification]));
    }

    /** @param array<string, mixed> $columns CMP_TES_SPECIFICATION_TYPE, CMP_MANUFACTURER, CMP_FAMILY, CMP_GENERATION, CMP_MODEL, CMP_NAME, CMP_KEY */
    public function insert(array $columns, string $user): int
    {
        $this->connection->executeStatement('INSERT INTO CAT_COMPONENT (CMP_TES_SPECIFICATION_TYPE, CMP_MANUFACTURER, CMP_FAMILY, CMP_GENERATION, CMP_MODEL, CMP_NAME, CMP_KEY, CMP_USU_CREATED_BY)
            VALUES (:CMP_TES_SPECIFICATION_TYPE, :CMP_MANUFACTURER, :CMP_FAMILY, :CMP_GENERATION, :CMP_MODEL, :CMP_NAME, :CMP_KEY, :usuario)', [...$columns, 'usuario' => $user]);

        return (int) $this->connection->fetchOne('SELECT CMP_COMPONENT FROM CAT_COMPONENT WHERE CMP_TES_SPECIFICATION_TYPE = :t AND CMP_KEY = :k AND CMP_ACTIVE = 1',
            ['t' => $columns['CMP_TES_SPECIFICATION_TYPE'], 'k' => $columns['CMP_KEY']]);
    }

    /** @param array<string, mixed> $columns */
    public function update(int $id, array $columns, string $user): void
    {
        $set = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($columns)));
        $this->connection->executeStatement("UPDATE CAT_COMPONENT SET {$set}, CMP_UPDATED_AT = SYSTIMESTAMP, CMP_USU_UPDATED_BY = :usuario WHERE CMP_COMPONENT = :id",
            [...$columns, 'usuario' => $user, 'id' => $id]);
    }

    /**
     * The assets and models that use `$from` take `$name` (its own new name after an edit, the target's after a
     * merge). The database trigger then points each value to the component with that name.
     *
     * @return array{assets: int, models: int}
     */
    public function repoint(int $from, string $name): array
    {
        return [
            'assets' => (int) $this->connection->executeStatement('UPDATE "INV_ESPECIFICACION" SET "ESP_Valor" = :n WHERE "ESP_CMP_Component" = :f', ['n' => $name, 'f' => $from]),
            'models' => (int) $this->connection->executeStatement('UPDATE CAT_MODEL_SPECIFICATION SET MSP_DEFAULT_VALUE = :n WHERE MSP_CMP_COMPONENT = :f', ['n' => $name, 'f' => $from]),
        ];
    }

    public function markMerged(int $from, int $into, string $user): void
    {
        $this->connection->executeStatement('UPDATE CAT_COMPONENT SET CMP_ACTIVE = 0, CMP_MERGED_INTO = :i, CMP_UPDATED_AT = SYSTIMESTAMP, CMP_USU_UPDATED_BY = :u WHERE CMP_COMPONENT = :f',
            ['i' => $into, 'u' => $user, 'f' => $from]);
    }

    /**
     * How many assets have the components of a type, grouped at one level, and how many people hold them today.
     * `$scope` is the site predicate of INV_ACTIVO for alias `a` (App\Seguridad\Alcance::lectura).
     *
     * @param array{0: string, 1: array<string, mixed>} $scope
     *
     * @return list<array<string, mixed>>
     */
    public function usage(int $specification, string $level, ?int $site, array $scope): array
    {
        $group = match ($level) {
            'manufacturer' => 'c.CMP_MANUFACTURER',
            'family' => 'c.CMP_MANUFACTURER, c.CMP_FAMILY',
            'generation' => 'c.CMP_MANUFACTURER, c.CMP_FAMILY, c.CMP_GENERATION',
            default => 'c.CMP_MANUFACTURER, c.CMP_FAMILY, c.CMP_GENERATION, c.CMP_MODEL, c.CMP_NAME, c.CMP_COMPONENT',
        };
        [$predicate, $params] = $scope;

        return $this->connection->fetchAllAssociative("SELECT {$group}, COUNT(DISTINCT a.\"ACT_Activo\") AS ASSETS, COUNT(DISTINCT m.\"PER_Persona\") AS PEOPLE
            FROM CAT_COMPONENT c
            JOIN \"INV_ESPECIFICACION\" e ON e.\"ESP_CMP_Component\" = c.CMP_COMPONENT
            JOIN \"INV_ACTIVO\" a ON a.\"ACT_Activo\" = e.\"ACT_Activo\"
            LEFT JOIN \"INV_MOVIMIENTO\" m ON m.\"ACT_Activo\" = a.\"ACT_Activo\" AND m.\"MOV_Fecha_Devolucion\" IS NULL
            WHERE c.CMP_TES_SPECIFICATION_TYPE = :t AND a.\"SED_Sede\" = NVL(:s, a.\"SED_Sede\") AND {$predicate}
            GROUP BY {$group} ORDER BY ASSETS DESC, {$group}", [...$params, 't' => $specification, 's' => $site]);
    }
}

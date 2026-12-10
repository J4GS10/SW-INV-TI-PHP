<?php

declare(strict_types=1);

namespace App\Telephony\Infrastructure;

use App\Db\InsercionOracle;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;

/** Phone extensions (TEL_EXTENSION) and their history, which the database writes: all their SQL lives here. */
final readonly class ExtensionStore
{
    private const string COLUMNS = 'x.EXT_EXTENSION, x.EXT_SED_SITE, x.EXT_NUMBER, x.EXT_ARE_AREA, x.EXT_POSITION, x.EXT_ACT_ASSET, x.EXT_NOTES, x.EXT_ACTIVE, x.ROW_VERSION,
        s."SED_Nombre", r."ARE_Nombre", a."ACT_Codigo_Interno"';
    private const string FROM = ' FROM TEL_EXTENSION x JOIN "INV_SEDE" s ON s."SED_Sede" = x.EXT_SED_SITE LEFT JOIN "INV_AREA" r ON r."ARE_Area" = x.EXT_ARE_AREA
        LEFT JOIN "INV_ACTIVO" a ON a."ACT_Activo" = x.EXT_ACT_ASSET ';

    public function __construct(private Connection $connection, private Alcance $scope)
    {
    }

    /** @return list<array<string, mixed>> */
    public function all(?int $site, ?string $asset, bool $inactive): array
    {
        [$where, $params] = $this->scope->lectura('TEL_EXTENSION', 'x');
        if (null !== $site) {
            $where .= ' AND x.EXT_SED_SITE = :site';
            $params['site'] = $site;
        }
        if (null !== $asset) {
            $where .= ' AND x.EXT_ACT_ASSET = :asset';
            $params['asset'] = $asset;
        }
        if (!$inactive) {
            $where .= ' AND x.EXT_ACTIVE = 1';
        }

        return $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.self::FROM.'WHERE '.$where
            .' ORDER BY s."SED_Nombre", LENGTH(x.EXT_NUMBER), x.EXT_NUMBER, x.EXT_EXTENSION', $params);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        [$where, $params] = $this->scope->lectura('TEL_EXTENSION', 'x');
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.self::FROM.'WHERE x.EXT_EXTENSION = :id AND '.$where, [...$params, 'id' => $id]);

        return false === $row ? null : $row;
    }

    public function inUse(int $site, string $number, ?int $except): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM TEL_EXTENSION WHERE EXT_ACTIVE = 1 AND EXT_SED_SITE = :s AND EXT_NUMBER = :n AND EXT_EXTENSION <> :x',
            ['s' => $site, 'n' => $number, 'x' => $except ?? -1]);
    }

    /** @param array<string, scalar|null> $columns */
    public function insert(array $columns, string $user): int
    {
        return (int) InsercionOracle::insertar($this->connection, 'TEL_EXTENSION', [...$columns, 'EXT_USU_CREATED_BY' => $user], 'EXT_EXTENSION');
    }

    /** @param array<string, scalar|null> $columns */
    public function update(int $id, array $columns, string $user): void
    {
        $set = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($columns)));
        $this->connection->executeStatement("UPDATE TEL_EXTENSION SET {$set}, EXT_UPDATED_AT = SYSTIMESTAMP, EXT_USU_UPDATED_BY = :usuario WHERE EXT_EXTENSION = :id",
            [...$columns, 'usuario' => $user, 'id' => $id]);
    }

    /** @return list<array<string, mixed>> newest first */
    public function history(int $id): array
    {
        return $this->connection->fetchAllAssociative('SELECT e.TXE_EVENT, e.TXE_TYPE, e.TXE_NUMBER, e.TXE_POSITION, e.TXE_CREATED_AT, r."ARE_Nombre", a."ACT_Codigo_Interno", u."USU_Username"
            FROM TEL_EXTENSION_EVENT e LEFT JOIN "INV_AREA" r ON r."ARE_Area" = e.TXE_ARE_AREA LEFT JOIN "INV_ACTIVO" a ON a."ACT_Activo" = e.TXE_ACT_ASSET
            LEFT JOIN "INV_USUARIO" u ON u."USU_Usuario" = e.TXE_USU_USER WHERE e.TXE_EXT_EXTENSION = :id ORDER BY e.TXE_EVENT DESC', ['id' => $id]);
    }
}

<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

use App\Dominio\Reloj;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;

/**
 * Cartridges installed in printers and their history. Reads carry the site scope of the reader
 * (layer 1); the VPD policy of CNS_CARTRIDGE (the printer must be visible) is layer 2.
 */
final readonly class CartridgeStore
{
    private const string COLUMNS = 'x.CRT_CARTRIDGE "ID", x.CRT_ACT_ASSET "ASSET", x.CRT_CON_CONSUMABLE "CONSUMABLE", c."CON_Nombre" "CONSUMABLE_NAME", '
        .'x.CRT_TYPE "TYPE", x.CRT_LEVEL "LVL", c."CON_Aviso_Nivel" "ALERT", x.CRT_INSTALLED_AT "INSTALLED_AT", x.CRT_REMOVED_AT "REMOVED_AT", '
        .'x.CRT_REMOVAL_REASON "REASON", a."SED_Sede" "SITE", a."ACT_Codigo_Interno" "ASSET_CODE"';
    private const string FROM = ' FROM CNS_CARTRIDGE x JOIN "INV_CONSUMIBLE" c ON c."CON_Consumible" = x.CRT_CON_CONSUMABLE '
        .'JOIN "INV_ACTIVO" a ON a."ACT_Activo" = x.CRT_ACT_ASSET';

    public function __construct(private Connection $connection, private Alcance $scope)
    {
    }

    /** @return array<string, mixed>|null the installed cartridge of a consumable in a printer, locked */
    public function installedForUpdate(string $asset, int $consumable): ?array
    {
        $id = $this->connection->fetchOne('SELECT CRT_CARTRIDGE FROM CNS_CARTRIDGE WHERE CRT_ACT_ASSET = :a AND CRT_CON_CONSUMABLE = :c AND CRT_REMOVED_AT IS NULL FOR UPDATE',
            ['a' => $asset, 'c' => $consumable]);

        return false === $id ? null : $this->find((int) $id);
    }

    /** @return array<string, mixed>|null locked, within the reader's scope */
    public function findForUpdate(int $id): ?array
    {
        [$where, $p] = $this->scope->lectura('INV_ACTIVO', 'a');
        $found = $this->connection->fetchOne('SELECT x.CRT_CARTRIDGE FROM CNS_CARTRIDGE x JOIN "INV_ACTIVO" a ON a."ACT_Activo" = x.CRT_ACT_ASSET '
            ."WHERE x.CRT_CARTRIDGE = :id AND {$where} FOR UPDATE OF x.CRT_LEVEL", [...$p, 'id' => $id]);

        return false === $found ? null : $this->find($id);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.self::FROM.' WHERE x.CRT_CARTRIDGE = :id', ['id' => $id]);

        return false === $row ? null : self::row($row);
    }

    public function install(string $asset, int $consumable, string $type, int $level, string $user): int
    {
        $this->connection->executeStatement('INSERT INTO CNS_CARTRIDGE (CRT_ACT_ASSET, CRT_CON_CONSUMABLE, CRT_TYPE, CRT_LEVEL, CRT_USU_INSTALLED_BY) '
            .'VALUES (:a, :c, :t, :l, :u)', ['a' => $asset, 'c' => $consumable, 't' => $type, 'l' => $level, 'u' => $user]);

        return (int) $this->connection->fetchOne('SELECT CRT_CARTRIDGE FROM CNS_CARTRIDGE WHERE CRT_ACT_ASSET = :a AND CRT_CON_CONSUMABLE = :c AND CRT_REMOVED_AT IS NULL',
            ['a' => $asset, 'c' => $consumable]);
    }

    public function setLevel(int $id, int $level): void
    {
        $this->connection->executeStatement('UPDATE CNS_CARTRIDGE SET CRT_LEVEL = :l WHERE CRT_CARTRIDGE = :id', ['id' => $id, 'l' => $level]);
    }

    public function remove(int $id, string $reason, string $user): void
    {
        $this->connection->executeStatement('UPDATE CNS_CARTRIDGE SET CRT_REMOVED_AT = SYSTIMESTAMP, CRT_REMOVAL_REASON = :r, CRT_USU_REMOVED_BY = :u '
            .'WHERE CRT_CARTRIDGE = :id AND CRT_REMOVED_AT IS NULL', ['id' => $id, 'r' => $reason, 'u' => $user]);
    }

    public function addReading(int $cartridge, string $kind, int $level, int $used, ?string $note, string $user): void
    {
        $this->connection->executeStatement('INSERT INTO CNS_CARTRIDGE_READING (RDG_CRT_CARTRIDGE, RDG_KIND, RDG_LEVEL, RDG_USED, RDG_NOTE, RDG_USU_USER) '
            .'VALUES (:c, :k, :l, :used, :n, :u)', ['c' => $cartridge, 'k' => $kind, 'l' => $level, 'used' => $used, 'n' => $note, 'u' => $user]);
    }

    /**
     * Cartridges of a printer (installed first, then the last removed ones) with their readings.
     *
     * @return list<array<string, mixed>>
     */
    public function ofAsset(string $asset, int $removedLimit = 20): array
    {
        [$where, $p] = $this->scope->lectura('INV_ACTIVO', 'a');
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::COLUMNS.self::FROM." WHERE x.CRT_ACT_ASSET = :asset AND {$where} "
            .'ORDER BY CASE WHEN x.CRT_REMOVED_AT IS NULL THEN 0 ELSE 1 END, x.CRT_REMOVED_AT DESC, x.CRT_CARTRIDGE DESC FETCH FIRST '.(50 + $removedLimit).' ROWS ONLY',
            [...$p, 'asset' => $asset]);
        if ([] === $rows) {
            return [];
        }
        $cartridges = array_map(self::row(...), $rows);
        $ids = array_map(static fn (array $c): int => $c['id'], $cartridges);
        $readings = [];
        foreach ($this->connection->fetchAllAssociative('SELECT r.RDG_CRT_CARTRIDGE "CARTRIDGE", r.RDG_KIND "KIND", r.RDG_LEVEL "LVL", r.RDG_USED "USED", r.RDG_NOTE "NOTE", '
            .'r.RDG_READ_AT "READ_AT", u."USU_Username" "USERNAME" FROM CNS_CARTRIDGE_READING r LEFT JOIN "INV_USUARIO" u ON u."USU_Usuario" = r.RDG_USU_USER '
            .'WHERE r.RDG_CRT_CARTRIDGE IN ('.implode(', ', $ids).') ORDER BY r.RDG_READING') as $r) {
            $readings[(int) $r['CARTRIDGE']][] = ['kind' => $r['KIND'], 'level' => (int) $r['LVL'], 'used' => (int) $r['USED'], 'note' => $r['NOTE'],
                'read_at' => Reloj::iso(Reloj::desdeBd((string) $r['READ_AT'])), 'by' => $r['USERNAME']];
        }

        return array_map(static fn (array $c): array => [...$c, 'readings' => $readings[$c['id']] ?? [],
            'used_total' => array_sum(array_map(static fn (array $x): int => $x['used'], $readings[$c['id']] ?? []))], $cartridges);
    }

    /**
     * Consumables a printer takes: cartridges compatible with its model.
     *
     * @return list<array{id: int, name: string, type: ?string, alert: ?int}>
     */
    public function compatibleWith(string $asset): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'name' => (string) $r['NAME'], 'type' => $r['TYPE'],
            'alert' => null === $r['ALERT'] ? null : (int) $r['ALERT']],
            $this->connection->fetchAllAssociative('SELECT c."CON_Consumible" "ID", c."CON_Nombre" "NAME", c."CON_Tipo_Cartucho" "TYPE", c."CON_Aviso_Nivel" "ALERT" '
                .'FROM "INV_CONSUMIBLE" c JOIN "INV_CONSUMIBLE_COMPATIBLE" cc ON cc."CON_Consumible" = c."CON_Consumible" '
                .'JOIN "INV_ACTIVO" a ON a."MOD_Modelo" = cc."MOD_Modelo" WHERE a."ACT_Activo" = :a AND c."CON_Activo" = 1 AND c."CON_Tipo_Cartucho" IS NOT NULL '
                .'ORDER BY c."CON_Nombre"', ['a' => $asset]));
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private static function row(array $r): array
    {
        return ['id' => (int) $r['ID'], 'asset_id' => (string) $r['ASSET'], 'asset_code' => (string) $r['ASSET_CODE'], 'consumable_id' => (int) $r['CONSUMABLE'],
            'consumable' => (string) $r['CONSUMABLE_NAME'], 'type' => (string) $r['TYPE'], 'level' => (int) $r['LVL'],
            'alert_level' => null === $r['ALERT'] ? null : (int) $r['ALERT'], 'site' => null === $r['SITE'] ? null : (int) $r['SITE'],
            'installed_at' => Reloj::iso(Reloj::desdeBd((string) $r['INSTALLED_AT'])),
            'removed_at' => null === $r['REMOVED_AT'] ? null : Reloj::iso(Reloj::desdeBd((string) $r['REMOVED_AT'])), 'removal_reason' => $r['REASON']];
    }
}

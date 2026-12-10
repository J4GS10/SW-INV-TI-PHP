<?php

declare(strict_types=1);

namespace App\Network\Infrastructure;

use App\Db\InsercionOracle;
use App\Network\Domain\InterfaceData;
use App\Network\Domain\MacAddress;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;

/** Network interfaces (NET_INTERFACE) and ranges (NET_RANGE): all their SQL lives here. */
final readonly class NetworkStore
{
    private const string INTERFACE_COLUMNS = 'n.NIC_INTERFACE, n.NIC_ACT_ASSET, n.NIC_KIND, n.NIC_MAC, n.NIC_IP_MODE, n.NIC_IP, n.NIC_PREVIOUS_IP, n.NIC_NOTES,
        n.NIC_SED_SITE, n.NIC_IN_SERVICE, n.ROW_VERSION';
    private const string RANGE_COLUMNS = 'r.RNG_RANGE, r.RNG_SED_SITE, r.RNG_NAME, r.RNG_CIDR, r.RNG_VLAN, r.RNG_NOTES, r.ROW_VERSION, s."SED_Nombre"';

    public function __construct(private Connection $connection, private Alcance $scope)
    {
    }

    // ---------------- Interfaces ----------------

    /** @return list<array<string, mixed>> */
    public function ofAsset(string $asset): array
    {
        return $this->connection->fetchAllAssociative('SELECT '.self::INTERFACE_COLUMNS.' FROM NET_INTERFACE n WHERE n.NIC_ACT_ASSET = :a ORDER BY n.NIC_INTERFACE', ['a' => $asset]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::INTERFACE_COLUMNS.' FROM NET_INTERFACE n WHERE n.NIC_INTERFACE = :id', ['id' => $id]);

        return false === $row ? null : $row;
    }

    /**
     * Interfaces of the devices in service, by site and address, with the device they belong to.
     *
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    public function page(?string $search, ?int $site, int $skip, int $limit): array
    {
        [$where, $params] = $this->scope->lectura('NET_INTERFACE', 'n');
        $where .= ' AND n.NIC_IN_SERVICE = 1';
        if (null !== $site) {
            $where .= ' AND n.NIC_SED_SITE = :site';
            $params['site'] = $site;
        }
        if (null !== $search && '' !== trim($search)) {
            $params['q'] = '%'.addcslashes(mb_strtolower(trim($search)), '\\%_').'%';
            $params['mac'] = '%'.(MacAddress::fragment($search) ?? '?').'%';
            $where .= " AND (n.NIC_IP LIKE :q ESCAPE '\\' OR n.NIC_MAC LIKE :mac OR LOWER(n.NIC_MAC) LIKE :q ESCAPE '\\' "
                ."OR LOWER(a.\"ACT_Codigo_Interno\") LIKE :q ESCAPE '\\' OR LOWER(a.\"ACT_Hostname\") LIKE :q ESCAPE '\\')";
        }
        $from = ' FROM NET_INTERFACE n JOIN "INV_ACTIVO" a ON a."ACT_Activo" = n.NIC_ACT_ASSET '
            .'LEFT JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = a."TAC_Tipo_Activo" LEFT JOIN "INV_SEDE" s ON s."SED_Sede" = n.NIC_SED_SITE WHERE '.$where;
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*)'.$from, $params);
        // An IPv4 address sorts by its octets, not as text (10.0.0.9 goes before 10.0.0.10).
        $octet = static fn (int $n): string => "TO_NUMBER(CASE WHEN INSTR(n.NIC_IP, ':') = 0 THEN REGEXP_SUBSTR(n.NIC_IP, '[0-9]+', 1, {$n}) END)";
        $rows = $this->connection->fetchAllAssociative('SELECT '.self::INTERFACE_COLUMNS.', a."ACT_Codigo_Interno", a."ACT_Hostname", t."TAC_Nombre", s."SED_Nombre"'.$from
            .' ORDER BY s."SED_Nombre", CASE WHEN n.NIC_IP IS NULL THEN 1 ELSE 0 END, '.implode(', ', array_map($octet, [1, 2, 3, 4]))
            .', n.NIC_IP, a."ACT_Codigo_Interno", n.NIC_INTERFACE OFFSET :skip ROWS FETCH NEXT :limit ROWS ONLY', [...$params, 'skip' => $skip, 'limit' => $limit]);

        return [$total, $rows];
    }

    public function macInUse(string $mac, ?int $except): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM NET_INTERFACE WHERE CASE WHEN NIC_IN_SERVICE = 1 THEN NIC_MAC END = :m AND NIC_INTERFACE <> :x',
            ['m' => $mac, 'x' => $except ?? -1]);
    }

    public function ipInUse(string $ip, ?int $site, ?int $except): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM NET_INTERFACE WHERE CASE WHEN NIC_IN_SERVICE = 1 THEN NIC_IP END = :i
            AND CASE WHEN NIC_IN_SERVICE = 1 AND NIC_IP IS NOT NULL THEN NVL(NIC_SED_SITE, -1) END = :s AND NIC_INTERFACE <> :x',
            ['i' => $ip, 's' => $site ?? -1, 'x' => $except ?? -1]);
    }

    public function insert(string $asset, InterfaceData $data, string $user): int
    {
        return (int) InsercionOracle::insertar($this->connection, 'NET_INTERFACE', ['NIC_ACT_ASSET' => $asset, 'NIC_KIND' => $data->kind, 'NIC_MAC' => $data->mac,
            'NIC_IP_MODE' => $data->ipMode, 'NIC_IP' => $data->ip, 'NIC_NOTES' => $data->notes, 'NIC_USU_CREATED_BY' => $user], 'NIC_INTERFACE');
    }

    public function update(int $id, InterfaceData $data, string $user): void
    {
        // Once it has an address of this site, the one it had in the previous site is no longer of interest.
        $this->connection->executeStatement('UPDATE NET_INTERFACE SET NIC_KIND = :k, NIC_MAC = :m, NIC_IP_MODE = :o, NIC_IP = :i, NIC_NOTES = :n,
            NIC_PREVIOUS_IP = DECODE(:has_ip, 1, NULL, NIC_PREVIOUS_IP), NIC_UPDATED_AT = SYSTIMESTAMP, NIC_USU_UPDATED_BY = :u WHERE NIC_INTERFACE = :id',
            ['k' => $data->kind, 'm' => $data->mac, 'o' => $data->ipMode, 'i' => $data->ip, 'n' => $data->notes, 'has_ip' => null === $data->ip ? 0 : 1, 'u' => $user, 'id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM NET_INTERFACE WHERE NIC_INTERFACE = :id', ['id' => $id]);
    }

    // ---------------- Ranges ----------------

    /** @return list<array<string, mixed>> */
    public function ranges(?int $site = null): array
    {
        [$where, $params] = $this->scope->lectura('NET_RANGE', 'r');
        if (null !== $site) {
            $where .= ' AND r.RNG_SED_SITE = :site';
            $params['site'] = $site;
        }

        return $this->connection->fetchAllAssociative('SELECT '.self::RANGE_COLUMNS.' FROM NET_RANGE r JOIN "INV_SEDE" s ON s."SED_Sede" = r.RNG_SED_SITE WHERE '.$where
            .' ORDER BY s."SED_Nombre", r.RNG_NAME, r.RNG_RANGE', $params);
    }

    /** @return array<string, mixed>|null */
    public function range(int $id): ?array
    {
        [$where, $params] = $this->scope->lectura('NET_RANGE', 'r');
        $row = $this->connection->fetchAssociative('SELECT '.self::RANGE_COLUMNS.' FROM NET_RANGE r JOIN "INV_SEDE" s ON s."SED_Sede" = r.RNG_SED_SITE WHERE r.RNG_RANGE = :id AND '.$where,
            [...$params, 'id' => $id]);

        return false === $row ? null : $row;
    }

    public function rangeExists(int $site, string $cidr, ?int $except): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM NET_RANGE WHERE RNG_SED_SITE = :s AND RNG_CIDR = :c AND RNG_RANGE <> :x', ['s' => $site, 'c' => $cidr, 'x' => $except ?? -1]);
    }

    /** @param array{name: string, cidr: string, vlan: ?int, notes: ?string} $data */
    public function insertRange(int $site, array $data, string $user): int
    {
        return (int) InsercionOracle::insertar($this->connection, 'NET_RANGE', ['RNG_SED_SITE' => $site, 'RNG_NAME' => $data['name'], 'RNG_CIDR' => $data['cidr'],
            'RNG_VLAN' => $data['vlan'], 'RNG_NOTES' => $data['notes'], 'RNG_USU_CREATED_BY' => $user], 'RNG_RANGE');
    }

    /** @param array{name: string, cidr: string, vlan: ?int, notes: ?string} $data */
    public function updateRange(int $id, array $data, string $user): void
    {
        $this->connection->executeStatement('UPDATE NET_RANGE SET RNG_NAME = :n, RNG_CIDR = :c, RNG_VLAN = :v, RNG_NOTES = :o, RNG_UPDATED_AT = SYSTIMESTAMP, RNG_USU_UPDATED_BY = :u
            WHERE RNG_RANGE = :id', ['n' => $data['name'], 'c' => $data['cidr'], 'v' => $data['vlan'], 'o' => $data['notes'], 'u' => $user, 'id' => $id]);
    }

    public function deleteRange(int $id): void
    {
        $this->connection->executeStatement('DELETE FROM NET_RANGE WHERE RNG_RANGE = :id', ['id' => $id]);
    }
}

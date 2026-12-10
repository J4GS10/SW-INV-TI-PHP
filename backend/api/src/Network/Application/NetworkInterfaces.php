<?php

declare(strict_types=1);

namespace App\Network\Application;

use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Inventario\Activos;
use App\Inventario\Infrastructure\Kardex;
use App\Network\Domain\InterfaceData;
use App\Network\Infrastructure\NetworkStore;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;

/**
 * The network interfaces of an asset. A MAC is never repeated in the company, nor an address within a site,
 * between devices in service (Oracle guarantees both with unique indexes). An address outside the ranges of
 * its site is saved and flagged. Every change stays in the history of the asset and in the audit log.
 */
final readonly class NetworkInterfaces
{
    private const string REASON = 'Interfaz de red';

    public function __construct(
        private NetworkStore $store,
        private NetworkRanges $ranges,
        private Activos $assets,
        private Kardex $kardex,
        private GobiernoRepositorio $audit,
        private Alcance $scope,
        private Transaccion $transaction,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function ofAsset(string $asset): array
    {
        $outside = $this->ranges->checker(self::siteOf($this->assets->filaO404($asset)));

        return array_map(static fn (array $r): array => self::toApi($r, $outside), $this->store->ofAsset($asset));
    }

    /** @return array{total: int, items: list<array<string, mixed>>} */
    public function page(?string $search, ?int $site, int $skip, int $limit): array
    {
        [$total, $rows] = $this->store->page($search, $site, $skip, $limit);
        $outside = $this->ranges->checker();

        return ['total' => $total, 'items' => array_map(static fn (array $r): array => [...self::toApi($r, $outside), 'asset_code' => $r['ACT_Codigo_Interno'],
            'hostname' => $r['ACT_Hostname'], 'asset_type' => $r['TAC_Nombre'], 'site' => $r['SED_Nombre']], $rows)];
    }

    /** @return array<string, mixed> */
    public function add(string $asset, InterfaceData $data, string $user, ?string $ip): array
    {
        return $this->transaction->ejecutar(function () use ($asset, $data, $user, $ip): array {
            $row = $this->lockInService($asset);
            $this->requireFree($data, self::siteOf($row), null);
            $id = $this->store->insert($asset, $data, $user);
            $this->record('CREATE', $row, $id, null, $data->summary(), $user, $ip);

            return $this->get($id);
        });
    }

    /** @return array<string, mixed> */
    public function update(int $id, InterfaceData $data, string $user, ?string $ip): array
    {
        return $this->transaction->ejecutar(function () use ($id, $data, $user, $ip): array {
            $current = $this->found($id);
            $row = $this->lockInService((string) $current['NIC_ACT_ASSET']);
            $this->requireFree($data, self::siteOf($row), $id);
            $this->store->update($id, $data, $user);
            $before = self::describe($current);
            if ($before !== $data->summary()) {
                $this->record('UPDATE', $row, $id, $before, $data->summary(), $user, $ip);
            }

            return $this->get($id);
        });
    }

    public function remove(int $id, string $user, ?string $ip): void
    {
        $this->transaction->ejecutar(function () use ($id, $user, $ip): void {
            $current = $this->found($id);
            $asset = (string) $current['NIC_ACT_ASSET'];
            $this->assets->bloquearEnOrden([$asset]);
            $this->store->delete($id);
            $this->record('DELETE', $this->assets->filaO404($asset), $id, self::describe($current), null, $user, $ip);
        });
    }

    /** @return array<string, mixed> */
    private function found(int $id): array
    {
        $row = $this->store->find($id);
        // The asset decides who sees it: one out of the user's sites is as if it did not exist.
        if (null === $row || null === $this->assets->fila((string) $row['NIC_ACT_ASSET'])) {
            throw ErrorDominio::noEncontrado('NETWORK_INTERFACE_NOT_FOUND');
        }

        return $row;
    }

    /** @return array<string, mixed> the asset, locked so that its site does not change meanwhile */
    private function lockInService(string $asset): array
    {
        $this->assets->bloquearEnOrden([$asset]);
        $row = $this->assets->filaO404($asset);
        if (null !== $row['ACT_Baja_Fecha']) {
            throw ErrorDominio::conflicto('ASSET_DECOMMISSIONED');
        }

        return $row;
    }

    private function requireFree(InterfaceData $data, ?int $site, ?int $except): void
    {
        // Elevated: a MAC repeated in a site this user does not see is still repeated.
        [$mac, $address] = $this->scope->elevado(fn (): array => [
            null !== $data->mac && $this->store->macInUse($data->mac, $except),
            null !== $data->ip && $this->store->ipInUse($data->ip, $site, $except),
        ]);
        if ($mac) {
            throw ErrorDominio::conflicto('MAC_ADDRESS_ALREADY_EXISTS');
        }
        if ($address) {
            throw ErrorDominio::conflicto('IP_ADDRESS_ALREADY_EXISTS');
        }
    }

    /** @param array<string, mixed> $asset */
    private function record(string $action, array $asset, int $id, ?string $before, ?string $after, string $user, ?string $ip): void
    {
        $this->kardex->registrar('CAMBIO_DATOS', activo: $asset, usuario: $user, motivo: self::REASON, detalle: ['interfaz_red' => ['antes' => $before, 'despues' => $after]]);
        $this->audit->registrarAuditoria($action, 'NET_INTERFACE', ['id' => $id, 'activo' => Ident::aTexto((string) $asset['ACT_Activo']), 'codigo' => $asset['ACT_Codigo_Interno'],
            'antes' => $before, 'despues' => $after], $user, $ip, sedeId: self::siteOf($asset));
    }

    /** @return array<string, mixed> */
    private function get(int $id): array
    {
        $row = $this->store->find($id) ?? throw new \LogicException('The interface just written is not there.');

        return self::toApi($row, $this->ranges->checker(null === $row['NIC_SED_SITE'] ? null : (int) $row['NIC_SED_SITE']));
    }

    /** @param array<string, mixed> $asset */
    private static function siteOf(array $asset): ?int
    {
        return null === $asset['SED_Sede'] ? null : (int) $asset['SED_Sede'];
    }

    /** @param array<string, mixed> $r */
    private static function describe(array $r): string
    {
        return InterfaceData::describe((string) $r['NIC_KIND'], $r['NIC_MAC'], (string) $r['NIC_IP_MODE'], $r['NIC_IP']);
    }

    /**
     * @param array<string, mixed>          $r
     * @param \Closure(?int, ?string): bool $outside
     *
     * @return array<string, mixed>
     */
    private static function toApi(array $r, \Closure $outside): array
    {
        $site = null === $r['NIC_SED_SITE'] ? null : (int) $r['NIC_SED_SITE'];

        return ['id' => (int) $r['NIC_INTERFACE'], 'asset_id' => Ident::aTexto((string) $r['NIC_ACT_ASSET']), 'kind' => $r['NIC_KIND'], 'mac' => $r['NIC_MAC'], 'ip_mode' => $r['NIC_IP_MODE'],
            'ip' => $r['NIC_IP'], 'previous_ip' => $r['NIC_PREVIOUS_IP'], 'notes' => $r['NIC_NOTES'], 'site_id' => $site,
            'out_of_range' => $outside($site, $r['NIC_IP']), 'row_version' => (int) $r['ROW_VERSION']];
    }
}

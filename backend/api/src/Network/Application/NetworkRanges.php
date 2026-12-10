<?php

declare(strict_types=1);

namespace App\Network\Application;

use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Network\Domain\Cidr;
use App\Network\Infrastructure\NetworkStore;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;

/** The network ranges of each site. They only warn: a device with an address outside them is saved and flagged. */
final readonly class NetworkRanges
{
    public function __construct(private NetworkStore $store, private GobiernoRepositorio $audit, private Alcance $scope, private Transaccion $transaction)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $site): array
    {
        return array_map(self::toApi(...), $this->store->ranges($site));
    }

    /**
     * @param array{name: string, cidr: string, vlan: ?int, notes: ?string} $input
     *
     * @return array<string, mixed>
     */
    public function create(?int $site, array $input, string $user, ?string $ip): array
    {
        $site = (int) $this->scope->exigirSede($site);
        $input['cidr'] = Cidr::parse($input['cidr'])->text();

        return $this->transaction->ejecutarUnica(function () use ($site, $input, $user, $ip): array {
            $this->requireFree($site, $input['cidr'], null);
            $id = $this->store->insertRange($site, $input, $user);
            $this->audit->registrarAuditoria('CREATE', 'NET_RANGE', ['id' => $id, ...$input], $user, $ip, sedeId: $site);

            return self::toApi($this->found($id));
        }, ErrorDominio::conflicto('NETWORK_RANGE_ALREADY_EXISTS'));
    }

    /**
     * @param array{name: string, cidr: string, vlan: ?int, notes: ?string} $input
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $input, string $user, ?string $ip): array
    {
        $input['cidr'] = Cidr::parse($input['cidr'])->text();

        return $this->transaction->ejecutarUnica(function () use ($id, $input, $user, $ip): array {
            $current = $this->found($id);
            $site = (int) $current['RNG_SED_SITE'];
            $this->requireFree($site, $input['cidr'], $id);
            $this->store->updateRange($id, $input, $user);
            $this->audit->registrarAuditoria('UPDATE', 'NET_RANGE', ['id' => $id, 'antes' => $current['RNG_CIDR'], ...$input], $user, $ip, sedeId: $site);

            return self::toApi($this->found($id));
        }, ErrorDominio::conflicto('NETWORK_RANGE_ALREADY_EXISTS'));
    }

    public function delete(int $id, string $user, ?string $ip): void
    {
        $this->transaction->ejecutar(function () use ($id, $user, $ip): void {
            $current = $this->found($id);
            $this->store->deleteRange($id);
            $this->audit->registrarAuditoria('DELETE', 'NET_RANGE', ['id' => $id, 'nombre' => $current['RNG_NAME'], 'cidr' => $current['RNG_CIDR']], $user, $ip,
                sedeId: (int) $current['RNG_SED_SITE']);
        });
    }

    /**
     * Tells whether an address is outside every range of its site. A site without ranges warns about nothing.
     *
     * @return \Closure(?int, ?string): bool
     */
    public function checker(?int $site = null): \Closure
    {
        $bySite = [];
        foreach ($this->store->ranges($site) as $r) {
            $bySite[(int) $r['RNG_SED_SITE']][] = Cidr::parse((string) $r['RNG_CIDR']);
        }

        return static function (?int $of, ?string $address) use ($bySite): bool {
            $ranges = null === $of || null === $address ? [] : ($bySite[$of] ?? []);

            return [] !== $ranges && !array_any($ranges, static fn (Cidr $c): bool => $c->contains((string) $address));
        };
    }

    private function requireFree(int $site, string $cidr, ?int $except): void
    {
        if ($this->store->rangeExists($site, $cidr, $except)) {
            throw ErrorDominio::conflicto('NETWORK_RANGE_ALREADY_EXISTS');
        }
    }

    /** @return array<string, mixed> */
    private function found(int $id): array
    {
        return $this->store->range($id) ?? throw ErrorDominio::noEncontrado('NETWORK_RANGE_NOT_FOUND');
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private static function toApi(array $r): array
    {
        return ['id' => (int) $r['RNG_RANGE'], 'site_id' => (int) $r['RNG_SED_SITE'], 'site' => $r['SED_Nombre'], 'name' => $r['RNG_NAME'], 'cidr' => $r['RNG_CIDR'],
            'vlan' => null === $r['RNG_VLAN'] ? null : (int) $r['RNG_VLAN'], 'notes' => $r['RNG_NOTES'], 'row_version' => (int) $r['ROW_VERSION']];
    }
}

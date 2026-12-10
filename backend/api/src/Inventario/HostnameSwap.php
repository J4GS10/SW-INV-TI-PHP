<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Db\RowChangedByAnotherUser;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Inventario\Infrastructure\ActivosStore;
use App\Inventario\Infrastructure\Kardex;
use App\Repositorio\GobiernoRepositorio;

/**
 * Two assets in service exchange their hostnames. The name is unique among assets in service, so editing them one
 * by one would leave one without a name halfway; here both change in a single statement. If only one has a name,
 * it moves to the other. Both histories record it. The system only keeps the name: it changes nothing in Windows.
 */
final readonly class HostnameSwap
{
    public function __construct(
        private Activos $assets,
        private ActivosStore $store,
        private Kardex $kardex,
        private GobiernoRepositorio $audit,
        private Transaccion $transaction,
    ) {
    }

    /**
     * @param string   $asset        hex
     * @param string   $other        hex
     * @param int|null $otherVersion ROW_VERSION of the other asset as the screen showed it (the first one travels in If-Match)
     *
     * @return array{asset: array<string, mixed>, other: array<string, mixed>}
     */
    public function swap(string $asset, string $other, ?int $otherVersion, string $user, ?string $ip): array
    {
        if ($asset === $other) {
            throw ErrorDominio::noProcesable('HOSTNAME_SWAP_SAME_ASSET');
        }

        return $this->transaction->ejecutar(function () use ($asset, $other, $otherVersion, $user, $ip): array {
            $this->assets->bloquearEnOrden([$asset, $other]);
            $first = $this->inService($asset);
            $second = $this->inService($other);
            if (null !== $otherVersion && $otherVersion !== (int) $second['ROW_VERSION']) {
                throw new RowChangedByAnotherUser('INV_ACTIVO', $otherVersion, (int) $second['ROW_VERSION']);
            }
            $names = [(string) $first['ACT_Hostname'], (string) $second['ACT_Hostname']];
            if (['', ''] === $names) {
                throw ErrorDominio::noProcesable('HOSTNAME_SWAP_WITHOUT_NAMES');
            }
            $this->store->swapHostnames($asset, $other, $names[1] ?: null, $names[0] ?: null);
            $this->record($first, $second, $names[1], $user);
            $this->record($second, $first, $names[0], $user);
            foreach ([[$first, $second], [$second, $first]] as [$row, $peer]) {
                $this->audit->registrarAuditoria('HOSTNAME_SWAP', 'INV_ACTIVO', ['activo_id' => Ident::aTexto((string) $row['ACT_Activo']),
                    'antes' => $row['ACT_Hostname'], 'despues' => $peer['ACT_Hostname'], 'intercambio_con' => $peer['ACT_Codigo_Interno']],
                    $user, $ip, sedeId: null === $row['SED_Sede'] ? null : (int) $row['SED_Sede']);
            }

            return ['asset' => $this->assets->aApi($this->assets->fila($asset) ?? $first), 'other' => $this->assets->aApi($this->assets->fila($other) ?? $second)];
        });
    }

    /** @return array<string, mixed> */
    private function inService(string $asset): array
    {
        $row = $this->assets->fila($asset) ?? throw ErrorDominio::noEncontrado('ASSET_NOT_FOUND');
        if (null !== $row['ACT_Baja_Fecha']) {
            throw ErrorDominio::conflicto('HOSTNAME_SWAP_DECOMMISSIONED');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $peer
     */
    private function record(array $row, array $peer, string $name, string $user): void
    {
        $this->kardex->registrar('CAMBIO_DATOS', activo: $row, usuario: $user, motivo: 'Intercambio de hostname',
            detalle: ['hostname' => ['antes' => $row['ACT_Hostname'], 'despues' => '' === $name ? null : $name], 'intercambio_con' => $peer['ACT_Codigo_Interno']]);
    }
}

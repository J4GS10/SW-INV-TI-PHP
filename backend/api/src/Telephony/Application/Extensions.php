<?php

declare(strict_types=1);

namespace App\Telephony\Application;

use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Dominio\Reloj;
use App\Dominio\ExtraFunction;
use App\Dominio\Roles;
use App\Inventario\Activos;
use App\Inventario\Infrastructure\DatosActivos;
use App\Inventario\Infrastructure\Kardex;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;
use App\Seguridad\UsuarioActual;
use App\Telephony\Infrastructure\ExtensionStore;

/**
 * The internal phone directory. An extension belongs to an area or a position, not to the phone: when the phone
 * is replaced or decommissioned the extension stays and takes the new one. Active numbers are not repeated
 * within a site. An extension is never deleted, it is deactivated, and the database writes its history.
 */
final readonly class Extensions
{
    public function __construct(
        private ExtensionStore $store,
        private Activos $assets,
        private DatosActivos $places,
        private Kardex $kardex,
        private GobiernoRepositorio $audit,
        private Alcance $scope,
        private UsuarioActual $current,
        private Transaccion $transaction,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $site, ?string $asset, bool $inactive): array
    {
        return array_map($this->toApi(...), $this->store->all($site, $asset, $inactive));
    }

    /**
     * @param array{number: string, area_id: ?int, position: ?string, asset_id: ?string, notes: ?string} $input
     *
     * @return array<string, mixed>
     */
    public function create(?int $site, array $input, string $user, ?string $ip): array
    {
        $site = (int) $this->scope->exigirSede($site);

        return $this->transaction->ejecutarUnica(function () use ($site, $input, $user, $ip): array {
            $columns = $this->columns($site, $input, null);
            $id = $this->store->insert(['EXT_SED_SITE' => $site, ...$columns], $user);
            $this->linked(null, $columns['EXT_ACT_ASSET'], $input['number'], $user);
            $this->audit->registrarAuditoria('CREATE', 'TEL_EXTENSION', ['id' => $id, ...$input], $user, $ip, sedeId: $site);

            return $this->toApi($this->found($id));
        }, ErrorDominio::conflicto('EXTENSION_ALREADY_EXISTS'));
    }

    /**
     * @param array{number: string, area_id: ?int, position: ?string, asset_id: ?string, notes: ?string} $input
     *
     * @return array<string, mixed>
     */
    public function update(int $id, array $input, string $user, ?string $ip): array
    {
        return $this->transaction->ejecutarUnica(function () use ($id, $input, $user, $ip): array {
            $current = $this->found($id);
            $site = (int) $current['EXT_SED_SITE'];
            if (1 !== (int) $current['EXT_ACTIVE']) {
                throw ErrorDominio::conflicto('EXTENSION_INACTIVE');
            }
            $columns = $this->columns($site, $input, $id);
            $this->store->update($id, $columns, $user);
            $this->linked(self::device($current), $columns['EXT_ACT_ASSET'], $input['number'], $user);
            $this->audit->registrarAuditoria('UPDATE', 'TEL_EXTENSION', ['id' => $id, 'antes' => $current['EXT_NUMBER'], ...$input], $user, $ip, sedeId: $site);

            return $this->toApi($this->found($id));
        }, ErrorDominio::conflicto('EXTENSION_ALREADY_EXISTS'));
    }

    /**
     * Deactivating frees the number and the phone; the history stays.
     *
     * @return array<string, mixed>
     */
    public function setActive(int $id, bool $active, string $user, ?string $ip): array
    {
        return $this->transaction->ejecutarUnica(function () use ($id, $active, $user, $ip): array {
            $current = $this->found($id);
            $site = (int) $current['EXT_SED_SITE'];
            if ($active && $this->store->inUse($site, (string) $current['EXT_NUMBER'], $id)) {
                throw ErrorDominio::conflicto('EXTENSION_ALREADY_EXISTS');
            }
            $this->store->update($id, $active ? ['EXT_ACTIVE' => 1] : ['EXT_ACTIVE' => 0, 'EXT_ACT_ASSET' => null], $user);
            if (!$active) {
                $this->linked(self::device($current), null, (string) $current['EXT_NUMBER'], $user);
            }
            $this->audit->registrarAuditoria('UPDATE', 'TEL_EXTENSION', ['id' => $id, 'extension' => $current['EXT_NUMBER'], 'activa' => $active], $user, $ip, sedeId: $site);

            return $this->toApi($this->found($id));
        }, ErrorDominio::conflicto('EXTENSION_ALREADY_EXISTS'));
    }

    /** @return list<array<string, mixed>> */
    public function history(int $id): array
    {
        $this->found($id);
        $device = $this->seesDevices();

        return array_map(static fn (array $e): array => ['id' => (int) $e['TXE_EVENT'], 'type' => $e['TXE_TYPE'], 'at' => Reloj::iso(Reloj::desdeBd((string) $e['TXE_CREATED_AT'])),
            'number' => $e['TXE_NUMBER'], 'area' => $e['ARE_Nombre'], 'position' => $e['TXE_POSITION'], 'asset_code' => $device ? $e['ACT_Codigo_Interno'] : null,
            'user' => $e['USU_Username']], $this->store->history($id));
    }

    /**
     * @param array{number: string, area_id: ?int, position: ?string, asset_id: ?string, notes: ?string} $input
     *
     * @return array{EXT_NUMBER: string, EXT_ARE_AREA: ?int, EXT_POSITION: ?string, EXT_ACT_ASSET: ?string, EXT_NOTES: ?string}
     */
    private function columns(int $site, array $input, ?int $except): array
    {
        if (null === $input['area_id'] && null === $input['position']) {
            throw ErrorDominio::noProcesable('EXTENSION_NEEDS_AREA_OR_POSITION');
        }
        if (null !== $input['area_id'] && (int) $this->places->sedeDeArea($input['area_id']) !== $site) {
            throw ErrorDominio::noProcesable('EXTENSION_AREA_OF_ANOTHER_SITE');
        }
        if (null !== $input['asset_id']) {
            $this->assets->bloquearEnOrden([$input['asset_id']]);
            $asset = $this->assets->filaO404($input['asset_id']);
            if (null !== $asset['ACT_Baja_Fecha']) {
                throw ErrorDominio::conflicto('ASSET_DECOMMISSIONED');
            }
            if ((int) $asset['SED_Sede'] !== $site) {
                throw ErrorDominio::noProcesable('EXTENSION_DEVICE_OF_ANOTHER_SITE');
            }
        }
        if ($this->store->inUse($site, $input['number'], $except)) {
            throw ErrorDominio::conflicto('EXTENSION_ALREADY_EXISTS');
        }

        return ['EXT_NUMBER' => $input['number'], 'EXT_ARE_AREA' => $input['area_id'], 'EXT_POSITION' => $input['position'], 'EXT_ACT_ASSET' => $input['asset_id'], 'EXT_NOTES' => $input['notes']];
    }

    /** The phones that lose or take the extension keep it in their own history too. */
    private function linked(?string $before, ?string $after, string $number, string $user): void
    {
        if ($before === $after) {
            return;
        }
        foreach ([[$before, ['antes' => $number, 'despues' => null]], [$after, ['antes' => null, 'despues' => $number]]] as [$asset, $change]) {
            $row = null === $asset ? null : $this->assets->fila($asset);
            if (null !== $row) {
                $this->kardex->registrar('CAMBIO_DATOS', activo: $row, usuario: $user, motivo: 'Extensión telefónica', detalle: ['extension' => $change]);
            }
        }
    }

    /** @param array<string, mixed> $row */
    private static function device(array $row): ?string
    {
        return null === $row['EXT_ACT_ASSET'] ? null : (string) $row['EXT_ACT_ASSET'];
    }

    /** @return array<string, mixed> */
    private function found(int $id): array
    {
        return $this->store->find($id) ?? throw ErrorDominio::noEncontrado('EXTENSION_NOT_FOUND');
    }

    /** Purchasing uses the directory but does not see the inventory. */
    private function seesDevices(): bool
    {
        return $this->current->usuario()->alcanza(Roles::LECTURA_INVENTARIO, ExtraFunction::ViewInventory);
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private function toApi(array $r): array
    {
        $device = $this->seesDevices() ? self::device($r) : null;

        return ['id' => (int) $r['EXT_EXTENSION'], 'site_id' => (int) $r['EXT_SED_SITE'], 'site' => $r['SED_Nombre'], 'number' => $r['EXT_NUMBER'],
            'area_id' => null === $r['EXT_ARE_AREA'] ? null : (int) $r['EXT_ARE_AREA'], 'area' => $r['ARE_Nombre'], 'position' => $r['EXT_POSITION'],
            'asset_id' => null === $device ? null : Ident::aTexto($device), 'asset_code' => null === $device ? null : $r['ACT_Codigo_Interno'],
            'notes' => $r['EXT_NOTES'], 'active' => 1 === (int) $r['EXT_ACTIVE'], 'row_version' => (int) $r['ROW_VERSION']];
    }
}

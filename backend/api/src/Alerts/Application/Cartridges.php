<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\CartridgeRules;
use App\Alerts\Infrastructure\CartridgeStore;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Inventario\Infrastructure\Kardex;
use App\Repositorio\GobiernoRepositorio;

/**
 * Cartridges in printers: what remains, what was used, when each one went in and came out.
 *
 * - Installing happens with the stock out of the consumable to the printer (it is already in the
 *   kardex as CONSUMIBLE_SALIDA): a DEDICADO cartridge starts at 100 %, a RECARGABLE one at the level
 *   written down. A cartridge of the same consumable already in the printer is removed first.
 * - Readings go to the cartridge history (with audit), refills and removals also to the kardex.
 * - After each change the ink alert of that cartridge is checked at once.
 */
final readonly class Cartridges
{
    public function __construct(
        private CartridgeStore $store,
        private Kardex $kardex,
        private GobiernoRepositorio $gobierno,
        private Transaccion $transaccion,
        private AlertEvaluator $alerts,
    ) {
    }

    /**
     * Called inside the stock-out transaction of a cartridge consumable delivered to a printer.
     *
     * @param array<string, mixed> $consumable row of INV_CONSUMIBLE
     *
     * @return array<string, mixed> the installed cartridge
     */
    public function install(string $asset, array $consumable, ?int $level, ?string $replaceReason, string $user, ?string $ip, ?int $site): array
    {
        $type = (string) $consumable['CON_Tipo_Cartucho'];
        $start = CartridgeRules::installLevel($type, $level);
        if (null === $start) {
            throw ErrorDominio::invalido('CARTRIDGE_LEVEL_REQUIRED');
        }
        $id = (int) $consumable['CON_Consumible'];
        $previous = $this->store->installedForUpdate($asset, $id);
        if (null !== $previous) {
            $this->removeLocked($previous, $replaceReason ?? 'CAMBIO', null, $user, $ip);
        }
        $new = $this->store->install($asset, $id, $type, $start, $user);
        $this->store->addReading($new, 'INSTALACION', $start, 0, null, $user);
        $this->gobierno->registrarAuditoria('CARTRIDGE_INSTALLED', 'CNS_CARTRIDGE', ['id' => $new, 'consumible' => $consumable['CON_Nombre'],
            'tipo' => $type, 'nivel' => $start, 'reemplaza' => $previous['id'] ?? null], $user, $ip, null, $site);
        $this->transaccion->alConfirmar(function () use ($new, $previous): void {
            $this->alerts->cartridge($new);
            if (null !== $previous) {
                $this->alerts->cartridge($previous['id']);
            }
        });

        return (array) $this->store->find($new);
    }

    /** @return array<string, mixed> */
    public function reading(int $id, int $level, ?string $note, string $user, ?string $ip): array
    {
        return $this->change($id, function (array $c) use ($level, $note, $user, $ip): void {
            $used = CartridgeRules::used($c['level'], CartridgeRules::clamp($level));
            $this->store->setLevel($c['id'], $level);
            $this->store->addReading($c['id'], 'LECTURA', $level, $used, $note, $user);
            $this->gobierno->registrarAuditoria('CARTRIDGE_READING', 'CNS_CARTRIDGE', ['id' => $c['id'], 'equipo' => $c['asset_code'],
                'consumible' => $c['consumable'], 'antes' => $c['level'], 'nivel' => $level, 'usado' => $used], $user, $ip, null, $c['site']);
        });
    }

    /** @return array<string, mixed> */
    public function refill(int $id, int $level, ?string $note, string $user, ?string $ip): array
    {
        return $this->change($id, function (array $c) use ($level, $note, $user, $ip): void {
            $new = CartridgeRules::refill($c['type'], $c['level'], $level);
            $this->store->setLevel($c['id'], $new);
            $this->store->addReading($c['id'], 'RECARGA', $new, 0, $note, $user);
            $this->kardex->registrar('CARTUCHO_RECARGADO', activoId: $c['asset_id'], consumible: $c['consumable_id'], referencia: $c['consumable'],
                motivo: $note, detalle: ['cartucho' => $c['id'], 'nivel_antes' => $c['level'], 'nivel' => $new], usuario: $user, sede: $c['site']);
            $this->gobierno->registrarAuditoria('CARTRIDGE_REFILLED', 'CNS_CARTRIDGE', ['id' => $c['id'], 'equipo' => $c['asset_code'],
                'consumible' => $c['consumable'], 'antes' => $c['level'], 'nivel' => $new], $user, $ip, null, $c['site']);
        });
    }

    /** @return array<string, mixed> */
    public function remove(int $id, string $reason, ?string $note, string $user, ?string $ip): array
    {
        if (!\in_array($reason, CartridgeRules::REMOVAL_REASONS, true)) {
            throw ErrorDominio::invalido('CARTRIDGE_REASON_INVALID');
        }

        return $this->change($id, fn (array $c) => $this->removeLocked($c, $reason, $note, $user, $ip));
    }

    /** @return array{compatible: list<array<string, mixed>>, cartridges: list<array<string, mixed>>} */
    public function ofAsset(string $asset): array
    {
        return [
            'compatible' => $this->store->compatibleWith($asset),
            'cartridges' => array_map(static fn (array $c): array => [...$c, 'asset_id' => Ident::aTexto($c['asset_id'])], $this->store->ofAsset($asset)),
        ];
    }

    /** @param array<string, mixed> $c a locked, installed cartridge */
    private function removeLocked(array $c, string $reason, ?string $note, string $user, ?string $ip): void
    {
        $this->store->remove($c['id'], $reason, $user);
        $this->store->addReading($c['id'], 'RETIRO', $c['level'], 0, $note, $user);
        $this->kardex->registrar('CARTUCHO_RETIRADO', activoId: $c['asset_id'], consumible: $c['consumable_id'], referencia: $c['consumable'],
            motivo: $reason, detalle: ['cartucho' => $c['id'], 'nivel' => $c['level'], 'nota' => $note], usuario: $user, sede: $c['site']);
        $this->gobierno->registrarAuditoria('CARTRIDGE_REMOVED', 'CNS_CARTRIDGE', ['id' => $c['id'], 'equipo' => $c['asset_code'],
            'consumible' => $c['consumable'], 'nivel' => $c['level'], 'motivo' => $reason], $user, $ip, null, $c['site']);
    }

    /**
     * @param \Closure(array<string, mixed>): void $apply
     *
     * @return array<string, mixed>
     */
    private function change(int $id, \Closure $apply): array
    {
        $this->transaccion->ejecutar(function () use ($id, $apply): void {
            $c = $this->store->findForUpdate($id) ?? throw ErrorDominio::noEncontrado('CARTRIDGE_NOT_FOUND');
            if (null !== $c['removed_at']) {
                throw ErrorDominio::conflicto('CARTRIDGE_ALREADY_REMOVED');
            }
            $apply($c);
            $this->transaccion->alConfirmar(fn () => $this->alerts->cartridge($id));
        });
        $c = (array) $this->store->find($id);

        return [...$c, 'asset_id' => Ident::aTexto($c['asset_id'])];
    }
}

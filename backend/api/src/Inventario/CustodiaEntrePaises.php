<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Accounting\Application\AssetTransfers;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;

/**
 * Asignar o transferir un equipo a alguien de una sede de otro país. El equipo cambia de dueño: la sede que lo entrega y la
 * que lo recibe acuerdan un precio (valor neto, costo de compra, otro monto o sin cargo), que queda en FIN_ASSET_TRANSFER, en
 * el kardex y en la ficha del equipo. Solo administración (ADMIN_TI) lo acuerda: quien no ve montos no puede fijarlos.
 *
 * Dentro del mismo país es la asignación o la transferencia de siempre.
 *
 * @phpstan-import-type Agreement from AssetTransfers
 */
final readonly class CustodiaEntrePaises
{
    public function __construct(
        private Movimientos $movimientos,
        private ReglasCustodia $custodia,
        private AssetTransfers $traspasos,
        private Transaccion $transaccion,
    ) {
    }

    /**
     * @param array<string, mixed> $d       MovimientoCreate (hex)
     * @param Agreement|null       $acuerdo
     *
     * @return array<string, mixed>
     */
    public function asignar(array $d, ?array $acuerdo, bool $puedeAcordar, string $hoy, string $usuario, ?string $ip): array
    {
        return $this->conPrecio((string) $d['ACT_Activo'], (int) $d['ARE_Area'], $acuerdo, $puedeAcordar, $hoy, $usuario,
            fn (?array $precio): array => $this->movimientos->asignar($d, $usuario, $ip, $precio));
    }

    /**
     * @param array<string, mixed> $d       TransferenciaCreate (hex)
     * @param Agreement|null       $acuerdo
     *
     * @return array<string, mixed>
     */
    public function transferir(array $d, ?array $acuerdo, bool $puedeAcordar, string $hoy, string $usuario, ?string $ip): array
    {
        return $this->conPrecio((string) $d['ACT_Activo'], (int) $d['ARE_Area_Destino'], $acuerdo, $puedeAcordar, $hoy, $usuario,
            fn (?array $precio): array => $this->movimientos->transferir($d, $usuario, $ip, $precio));
    }

    /**
     * @param Agreement|null                                                                        $acuerdo
     * @param \Closure(array{basis: string, amount: string, currency: string}|null): array<string, mixed> $operar
     *
     * @return array<string, mixed>
     */
    private function conPrecio(string $activo, int $area, ?array $acuerdo, bool $puedeAcordar, string $hoy, string $usuario, \Closure $operar): array
    {
        return $this->transaccion->ejecutar(function () use ($activo, $area, $acuerdo, $puedeAcordar, $hoy, $usuario, $operar): array {
            $duena = $this->traspasos->siteOf($activo);
            // El área se valida en la operación; aquí solo importa a qué país va.
            $destino = $this->custodia->existeArea($area) ? $this->custodia->sedeDeDestino($area) : null;
            if (null === $duena || null === $destino || !$this->custodia->cambiaDePais($duena, $destino)) {
                return $operar(null);
            }
            if (!$puedeAcordar) {
                throw ErrorDominio::conflicto('CROSS_COUNTRY_NEEDS_AGREED_PRICE');
            }
            if (null === $acuerdo) {
                throw ErrorDominio::noProcesable('TRANSFER_PRICE_REQUIRED');
            }
            $precio = $this->traspasos->price($activo, $acuerdo, new \DateTimeImmutable($hoy));
            $movimiento = $operar($precio);
            $this->traspasos->record($activo, Ident::aHex((string) $movimiento['MOV_Movimiento']), $duena, $destino, $hoy, $precio, $usuario);

            return $movimiento;
        });
    }
}

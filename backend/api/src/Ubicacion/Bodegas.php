<?php

declare(strict_types=1);

namespace App\Ubicacion;

use App\Dominio\ErrorDominio;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;
use App\Ubicacion\Infrastructure\BodegasStore;

/**
 * Bodega de TI de cada sede. Todo equipo tiene siempre dónde está: en bodega, donde trabaja la persona a quien se
 * entregó o en el área donde está instalado. Al entrar (alta, ingreso, importación) o al volver (devolución, salida
 * de la persona, retiro de un área, fin de una reparación, retiro de un componente) va a la bodega de su sede.
 *
 * Una bodega es un área del tipo de sistema BODEGA. Si la sede aún no tiene, se crea la primera («Bodega de TI»)
 * en su primer edificio y piso, o en un edificio y piso nuevos si la sede no tiene, y queda en la auditoría.
 */
final readonly class Bodegas
{
    public const string NOMBRE = 'Bodega de TI';
    public const string EDIFICIO = 'Edificio principal';
    public const string PISO = '1';

    public function __construct(private BodegasStore $datos, private Alcance $alcance, private GobiernoRepositorio $gobierno)
    {
    }

    /** La bodega de la sede (la más antigua si hay varias); la crea si no tiene ninguna. */
    public function deSede(int $sede, ?string $usuario = null): int
    {
        return $this->alcance->elevado(function () use ($sede, $usuario): int {
            // Dos altas a la vez en una sede sin bodega crearían dos: la sede se bloquea hasta que termine la transacción.
            $this->datos->bloquearSede($sede);
            $bodega = $this->datos->primeraDeSede($sede);
            if (null !== $bodega) {
                return $bodega;
            }
            $tipo = $this->datos->tipoBodega() ?? throw ErrorDominio::interno('WAREHOUSE_AREA_TYPE_MISSING');
            $edificio = $this->datos->primerEdificio($sede) ?? $this->datos->crearEdificio($sede, self::EDIFICIO);
            $nivel = $this->datos->primerNivel($edificio) ?? $this->datos->crearNivel($edificio, self::PISO);
            $bodega = $this->datos->crearArea($nivel, $tipo, self::NOMBRE);
            $this->gobierno->registrarAuditoria('CREATE', 'INV_AREA', ['ARE_Area' => $bodega, 'ARE_Nombre' => self::NOMBRE, 'SED_Sede' => $sede,
                'motivo' => 'WAREHOUSE_CREATED_FOR_SITE'], $usuario, sedeId: $sede);

            return $bodega;
        });
    }

    /** Donde queda un equipo que vuelve a bodega estando en `$actual`: ahí mismo si ya es una bodega de su sede; si no, la de la sede. */
    public function alVolver(int $sede, ?int $actual, ?string $usuario = null): int
    {
        if (null !== $actual) {
            $area = $this->alcance->elevado(fn (): ?array => $this->datos->area($actual));
            if (null !== $area && $area['bodega'] && $area['sede'] === $sede) {
                return $actual;
            }
        }

        return $this->deSede($sede, $usuario);
    }

    /**
     * Sede del área y si es una bodega; null si no existe.
     *
     * @return array{sede: int, bodega: bool}|null
     */
    public function ubicacion(int $area): ?array
    {
        return $this->alcance->elevado(fn (): ?array => $this->datos->area($area));
    }

    /** Si el área es una bodega con equipos dentro (de cualquier sede: no lo decide lo que ve quien pregunta). */
    public function tieneEquipos(int $area): bool
    {
        return $this->alcance->elevado(fn (): bool => true === ($this->datos->area($area)['bodega'] ?? false) && $this->datos->tieneEquipos($area));
    }

    /**
     * El área donde queda un equipo que entra a bodega: la elegida, que debe ser una bodega de su sede, o la de la sede.
     */
    public function paraEquipo(int $sede, ?int $elegida, ?string $usuario = null): int
    {
        if (null === $elegida) {
            return $this->deSede($sede, $usuario);
        }
        $area = $this->alcance->elevado(fn (): ?array => $this->datos->area($elegida));
        // Un área de una sede que el usuario no ve no se distingue de una que no existe (ni si es bodega).
        if (null === $area || !$this->alcance->permite($area['sede'])) {
            throw ErrorDominio::noEncontrado('AREA_NOT_FOUND');
        }
        if (!$area['bodega']) {
            throw ErrorDominio::invalido('AREA_IS_NOT_A_WAREHOUSE');
        }
        if ($area['sede'] !== $sede) {
            throw ErrorDominio::invalido('WAREHOUSE_OF_ANOTHER_SITE');
        }

        return $elegida;
    }
}

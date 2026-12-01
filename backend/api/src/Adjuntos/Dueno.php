<?php

declare(strict_types=1);

namespace App\Adjuntos;

use App\Dominio\Ident;

/** El registro al que pertenece un adjunto: activo (UUID en hex), ingreso, licencia o evento del kardex (entero). */
final readonly class Dueno
{
    private function __construct(public TipoDueno $tipo, public string|int $id)
    {
    }

    public static function activo(string $hex): self
    {
        return new self(TipoDueno::Activo, $hex);
    }

    public static function ingreso(int $id): self
    {
        return new self(TipoDueno::Ingreso, $id);
    }

    public static function licencia(int $id): self
    {
        return new self(TipoDueno::Licencia, $id);
    }

    /** Evento del kardex: la evidencia de un movimiento (foto, acta firmada, reporte). */
    public static function evento(int $id): self
    {
        return new self(TipoDueno::Evento, $id);
    }

    /** Identificador como aparece en la clave del objeto («activos/<uuid>/…», «ingresos/12/…»). */
    public function idEnRuta(): string
    {
        return TipoDueno::Activo === $this->tipo ? Ident::aTexto((string) $this->id) : (string) $this->id;
    }
}

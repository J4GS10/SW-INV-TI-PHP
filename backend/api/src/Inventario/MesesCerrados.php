<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Dominio\Calendario;
use App\Dominio\ErrorDominio;
use App\Inventario\Infrastructure\FotoCierreMensual;

/**
 * Un mes cerrado está congelado: lo que se registre después con una fecha de ese mes (una baja, una compra) cambiaría
 * sus cifras sin que la foto del cierre lo muestre, y el saldo inicial del mes siguiente dejaría de cuadrar con el
 * final del cerrado. Para corregirlo, un administrador de TI reabre el mes (con motivo y auditoría).
 */
final readonly class MesesCerrados
{
    public function __construct(private FotoCierreMensual $cierres, private Calendario $calendario)
    {
    }

    /** La fecha (AAAA-MM-DD) no cae en un mes cerrado de la sede ni en el futuro. */
    public function exigirAbierta(string $fecha, ?int $sede, string $futuro = 'DATE_IN_FUTURE'): void
    {
        $dia = substr($fecha, 0, 10);
        if ($dia > $this->calendario->hoy()) {
            throw ErrorDominio::invalido($futuro);
        }
        $cerrado = $this->cierres->ultimoMesCerrado($sede);
        if (null !== $cerrado && substr($dia, 0, 7) <= $cerrado) {
            throw ErrorDominio::invalido("DATE_IN_CLOSED_MONTH:{$cerrado}");
        }
    }
}

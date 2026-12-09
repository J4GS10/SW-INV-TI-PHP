<?php

declare(strict_types=1);

namespace App\Dominio;

use App\Config\Ajustes;

/**
 * El día de la organización (ORG_TIMEZONE). Las fechas de negocio (vencimientos, devoluciones previstas,
 * cierres de mes, fecha por defecto de una baja) se comparan con ESTE día, no con el día UTC: en Guatemala
 * (UTC−6), desde las 18:00 el día UTC ya es el siguiente y una licencia que vence hoy se tomaba por vencida.
 */
final readonly class Calendario
{
    public function __construct(private Ajustes $ajustes)
    {
    }

    /** Hoy en la organización, `Y-m-d`. */
    public function hoy(): string
    {
        return self::hoyEn($this->ajustes->zonaHoraria);
    }

    /** Hoy en la organización, a medianoche (sin hora útil): para restar fechas. */
    public function hoyFecha(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->hoy(), new \DateTimeZone('UTC'));
    }

    public static function hoyEn(string $zona, ?\DateTimeImmutable $ahora = null): string
    {
        return ($ahora ?? Reloj::ahora())->setTimezone(new \DateTimeZone($zona))->format('Y-m-d');
    }
}

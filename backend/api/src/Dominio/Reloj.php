<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Fechas del esquema: TIMESTAMP(6) en UTC sin zona. La sesión de Oracle usa
 * NLS_TIMESTAMP_FORMAT 'YYYY-MM-DD HH24:MI:SS.FF6' (App\Db\SesionOracle), así
 * que se leen y se vinculan como texto con microsegundos.
 */
final class Reloj
{
    public const string FORMATO_BD = 'Y-m-d H:i:s.u';

    public static function ahora(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public static function aBd(?\DateTimeImmutable $fecha): ?string
    {
        return $fecha?->setTimezone(new \DateTimeZone('UTC'))->format(self::FORMATO_BD);
    }

    public static function desdeBd(?string $valor): ?\DateTimeImmutable
    {
        if (null === $valor || '' === $valor) {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        // Oracle devuelve hasta 6 decimales; sin fracción en columnas DATE.
        $fecha = \DateTimeImmutable::createFromFormat(self::FORMATO_BD, $valor, $utc)
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $valor, $utc);
        if (false === $fecha) {
            throw new \UnexpectedValueException("Fecha de Oracle no reconocida: {$valor}");
        }

        return $fecha;
    }

    /**
     * Primer instante (en UTC, formato de la base) del día `Y-m-d` de la organización. Los filtros «desde» llegan
     * como día local: tomado como día UTC, en Guatemala (UTC−6) dejaba fuera lo ocurrido de 18:00 a medianoche.
     */
    public static function inicioDiaLocal(string $dia, string $zona): string
    {
        return self::aBd(self::diaLocal($dia, $zona)) ?? '';
    }

    /** Último instante (en UTC, formato de la base) del día `Y-m-d` de la organización: para los filtros «hasta». */
    public static function finDiaLocal(string $dia, string $zona): string
    {
        return self::aBd(self::diaLocal($dia, $zona)->modify('+1 day')->modify('-1 microsecond')) ?? '';
    }

    private static function diaLocal(string $dia, string $zona): \DateTimeImmutable
    {
        $fecha = \DateTimeImmutable::createFromFormat('!Y-m-d', $dia, new \DateTimeZone($zona));
        if (false === $fecha) {
            throw new \InvalidArgumentException("Día no reconocido: {$dia}");
        }

        return $fecha;
    }

    /** ISO 8601 sin zona, como `datetime.isoformat()` del backend anterior. */
    public static function iso(?\DateTimeImmutable $fecha): ?string
    {
        if (null === $fecha) {
            return null;
        }
        $f = $fecha->setTimezone(new \DateTimeZone('UTC'));

        return '000000' === $f->format('u') ? $f->format('Y-m-d\TH:i:s') : $f->format('Y-m-d\TH:i:s.u');
    }
}

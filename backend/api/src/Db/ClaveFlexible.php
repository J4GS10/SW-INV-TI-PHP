<?php

declare(strict_types=1);

namespace App\Db;

/**
 * Comparación de nombres que ignora mayúsculas, acentos, espacios y signos: «H.P.» es «HP», «Tecnologia» es
 * «Tecnología» e «Intelaf, S.A.» es «INTELAF SA». La usan las comprobaciones previas y los índices únicos
 * UQ_CI_* de los catálogos (Version20261215000000) con la MISMA expresión: si cambia aquí, hay que rehacerlos.
 * «+» y «#» sí distinguen (C, C++ y C#).
 *
 * TRANSLATE y no REGEXP_REPLACE: Oracle no admite expresiones regulares en un índice (ORA-01743).
 */
final class ClaveFlexible
{
    private const string SIGNOS = ' .,;-_/()&\'"';

    /** La expresión Oracle de la clave de una columna o parámetro ya entre comillas o con dos puntos. */
    public static function de(string $expresion): string
    {
        return "NLSSORT(TRANSLATE({$expresion}, 'a".str_replace("'", "''", self::SIGNOS)."', 'a'), 'NLS_SORT=BINARY_AI')";
    }

    /** «columna» y «:parametro» con la misma clave. */
    public static function igual(string $columna, string $parametro): string
    {
        return self::de($columna).' = '.self::de($parametro);
    }

    /** La misma comparación en memoria, para cotejar listas sin una consulta por nombre. */
    public static function texto(string $nombre): string
    {
        $descompuesto = \Normalizer::normalize($nombre, \Normalizer::FORM_D);
        $sinTildes = (string) preg_replace('/\p{Mn}+/u', '', false === $descompuesto ? $nombre : $descompuesto);

        return mb_strtolower(str_replace(str_split(self::SIGNOS), '', $sinTildes));
    }
}

<?php

declare(strict_types=1);

namespace App\Db;

/**
 * Comparación de nombres que ignora mayúsculas, acentos, espacios y signos: «H.P.» es «HP», «Tecnologia» es
 * «Tecnología» e «Intelaf, S.A.» es «INTELAF SA». La usan las comprobaciones de duplicados antes de escribir;
 * los índices únicos UQ_CI_* (mayúsculas y espacios) siguen siendo la garantía final.
 */
final class ClaveFlexible
{
    /** La expresión Oracle de la clave de una columna o parámetro ya entre comillas o con dos puntos. */
    public static function de(string $expresion): string
    {
        return "NLSSORT(REGEXP_REPLACE({$expresion}, '[^[:alnum:]]', ''), 'NLS_SORT=BINARY_AI')";
    }

    /** «columna» y «:parametro» con la misma clave. */
    public static function igual(string $columna, string $parametro): string
    {
        return self::de($columna).' = '.self::de($parametro);
    }
}

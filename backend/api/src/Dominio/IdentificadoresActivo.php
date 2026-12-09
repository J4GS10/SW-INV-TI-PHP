<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Una sola escritura para lo que identifica a un activo, venga del formulario, de la importación, de una
 * asignación o del ingreso por Compras: «pc-ventas01 » y «PC-VENTAS01» son el mismo equipo, y la serie
 * «5cd 1234xyz» es la «5CD1234XYZ» impresa en la etiqueta.
 */
final class IdentificadoresActivo
{
    /** Etiquetas de 1 a 63 letras, dígitos o guiones (sin guion al inicio ni al final), separadas por puntos (RFC 1123). */
    private const string HOSTNAME = '/^(?=.{1,253}$)[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?(?:\.[A-Z0-9](?:[A-Z0-9-]{0,61}[A-Z0-9])?)*$/';

    /**
     * @throws ErrorDominio 400 INVALID_HOSTNAME cuando no es un nombre de red válido
     */
    public static function hostname(string $valor): string
    {
        $hostname = strtoupper(trim($valor));
        if (1 !== preg_match(self::HOSTNAME, $hostname)) {
            throw ErrorDominio::invalido('INVALID_HOSTNAME');
        }

        return $hostname;
    }

    /** En mayúsculas y sin espacios: el lector de código de barras y quien la teclea escriben lo mismo. */
    public static function serie(string $valor): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $valor));
    }

    /**
     * Normaliza ACT_Hostname y ACT_Serie_Fabricante si vienen con valor; lo demás queda igual.
     *
     * @param array<string, mixed> $campos
     *
     * @return array<string, mixed>
     */
    public static function normalizar(array $campos): array
    {
        if (\is_string($campos['ACT_Hostname'] ?? null) && '' !== trim($campos['ACT_Hostname'])) {
            $campos['ACT_Hostname'] = self::hostname($campos['ACT_Hostname']);
        }
        if (\is_string($campos['ACT_Serie_Fabricante'] ?? null) && '' !== trim($campos['ACT_Serie_Fabricante'])) {
            $campos['ACT_Serie_Fabricante'] = self::serie($campos['ACT_Serie_Fabricante']);
        }

        return $campos;
    }
}

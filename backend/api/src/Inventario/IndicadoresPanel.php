<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Catalogo\VersionCatalogos;
use App\Inventario\Infrastructure\Productividad;
use App\Seguridad\Alcance;
use App\Seguridad\CacheAuth;

/**
 * Indicadores del panel guardados en Redis por alcance (rol y sedes) durante 60 s (mejora 10): son unas
 * 12 consultas seguidas y varias personas abren el panel a la vez. La clave lleva la versión de los datos,
 * que cambia con toda escritura de la API (la misma que avisa por Mercure): después de un cambio nadie ve
 * el panel viejo. Sin Redis se calcula como antes.
 */
final readonly class IndicadoresPanel
{
    private const int SEGUNDOS = 60;

    public function __construct(
        private Productividad $datos,
        private CacheAuth $cache,
        private VersionCatalogos $version,
        private Alcance $alcance,
    ) {
    }

    /** JSON de los indicadores del rol y las sedes del usuario actual. */
    public function json(string $rol): string
    {
        $v = $this->version->actual();
        if (null === $v) {
            return $this->calcular($rol);
        }
        $sedes = $this->alcance->sedesVisibles();
        $clave = 'panel:'.sha1(implode('|', [$v, $rol, null === $sedes ? '*' : implode(',', $sedes), date('Y-m-d')]));
        $guardado = $this->cache->obtenerTexto($clave);
        if (null !== $guardado) {
            return $guardado;
        }
        $json = $this->calcular($rol);
        $this->cache->guardarTexto($clave, $json, self::SEGUNDOS);

        return $json;
    }

    private function calcular(string $rol): string
    {
        // Las mismas opciones que JsonResponse: con o sin caché, la respuesta sale idéntica.
        return json_encode($this->datos->tablero($rol), \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_THROW_ON_ERROR);
    }
}

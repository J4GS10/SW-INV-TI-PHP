<?php

declare(strict_types=1);

namespace App\Catalogo;

use App\Seguridad\CacheAuth;

/**
 * Versión de los datos que muestran los catálogos, para responder 304 sin consultar Oracle (mejora 10).
 *
 * Una lista de catálogo incluye cuántos registros usan cada opción, así que cambia con cualquier escritura
 * de negocio: la versión cambia con TODA escritura exitosa de la API (PublishChangesListener, el mismo punto
 * que avisa por Mercure). Entre escrituras, las pantallas que se abren a la vez (los picos de 2 a 4 s con
 * 4 hilos) revalidan con If-None-Match y reciben 304. Sin Redis no hay versión: 200 con la lista, como antes.
 */
final readonly class VersionCatalogos
{
    private const string CLAVE = 'catalogos:version';
    private const int SEGUNDOS = 30 * 86400;

    public function __construct(private CacheAuth $cache)
    {
    }

    public function actual(): ?string
    {
        $v = $this->cache->obtenerTexto(self::CLAVE);
        if (null !== $v) {
            return $v;
        }
        if (true !== $this->cache->disponible()) {
            return null;
        }
        $this->subir();

        return $this->cache->obtenerTexto(self::CLAVE);
    }

    public function subir(): void
    {
        $this->cache->guardarTexto(self::CLAVE, bin2hex(random_bytes(8)), self::SEGUNDOS);
    }

    /** ETag de una lista: versión, catálogo, filtro y rol (por si un rol ve otra cosa). */
    public function etag(string $clave, bool $inactivos, string $rol): ?string
    {
        $v = $this->actual();

        return null === $v ? null : sha1("{$v}|{$clave}|".(int) $inactivos."|{$rol}");
    }
}

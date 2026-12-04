<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Dominio\Marca;
use App\Repositorio\ConfiguracionRepositorio;
use App\Seguridad\PalabrasDeLaOrganizacion;

/**
 * The brand as the SUPER_ADMIN left it in *Configuración*, read on every use: the API runs as a long-lived worker,
 * so a copy kept in memory would go stale after a change.
 */
final readonly class MarcaActual implements PalabrasDeLaOrganizacion
{
    public function __construct(private ConfiguracionRepositorio $configuracion)
    {
    }

    /** Never fails: an operations alert is sent precisely when the database is down, so it falls back to the default brand. */
    public function marca(): Marca
    {
        try {
            $config = $this->configuracion->leer();
        } catch (\Throwable) {
            return new Marca();
        }

        return new Marca(self::texto($config['SYS_Nombre_Sistema'] ?? null), self::texto($config['SYS_Nombre_Empresa'] ?? null));
    }

    public function palabras(): array
    {
        return $this->marca()->palabras();
    }

    private static function texto(mixed $valor): ?string
    {
        return \is_string($valor) ? $valor : null;
    }
}

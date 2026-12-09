<?php

declare(strict_types=1);

namespace App\Organizacion;

/**
 * Where a person works from, inside their site: the same site (Guatemala, for instance) has people at the office,
 * people working from home and people who split the week. Stored in INV_PERSONA.PER_Modalidad.
 */
enum WorkMode: string
{
    case Office = 'PRESENCIAL';
    case Remote = 'TELETRABAJO';
    case Hybrid = 'HIBRIDO';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

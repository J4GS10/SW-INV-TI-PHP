<?php

declare(strict_types=1);

namespace App\Seguridad;

/** Words a password must not contain because they name the organization or the system (its configured brand). */
interface PalabrasDeLaOrganizacion
{
    /** @return list<string> lowercase, at least 4 letters each */
    public function palabras(): array;
}

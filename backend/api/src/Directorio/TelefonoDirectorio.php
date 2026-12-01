<?php

declare(strict_types=1);

namespace App\Directorio;

use App\Dominio\Telefono;

/**
 * The phone Active Directory hands over (telephoneNumber or mobile, free text), as the person's two columns.
 * If it fits no known country it is kept as the number (its digits, never cut) when it fits the column, and
 * the sync summary flags it for review; if it does not fit, it is not stored and is flagged as well.
 */
final class TelefonoDirectorio
{
    /**
     * @return array{pais: ?string, numero: ?string, revisar: bool}
     */
    public static function separar(?string $texto): array
    {
        if (null === $texto || '' === trim($texto)) {
            return ['pais' => null, 'numero' => null, 'revisar' => false];
        }
        $telefono = Telefono::desdeTexto($texto);
        if (null !== $telefono) {
            return ['pais' => $telefono->pais, 'numero' => $telefono->numero, 'revisar' => false];
        }
        $digitos = (string) preg_replace('/\D+/', '', $texto);
        if (1 === preg_match('/^\d{4,15}$/', $digitos)) {
            return ['pais' => Telefono::PAIS_POR_DEFECTO, 'numero' => $digitos, 'revisar' => true];
        }

        return ['pais' => null, 'numero' => null, 'revisar' => true];
    }
}

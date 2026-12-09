<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * NIT de Guatemala (SAT): el número y su dígito verificador módulo 11, que es «K» cuando vale 10. Se guarda
 * como «1234567-8»: «12345678», «1234567 8» y «1.234.567-8» son el mismo proveedor. Solo se exige a un
 * proveedor de Guatemala; el de otro país lleva su propia identificación fiscal.
 */
final class NitGuatemala
{
    /**
     * @throws ErrorDominio 400 SUPPLIER_TAX_ID_INVALID si el formato o el dígito verificador no cuadran
     */
    public static function normalizar(string $valor): string
    {
        $limpio = strtoupper((string) preg_replace('/[\s.\-]/', '', $valor));
        if (1 !== preg_match('/^(\d{1,12})([\dK])$/', $limpio, $partes) || self::verificador($partes[1]) !== $partes[2]) {
            throw ErrorDominio::invalido('SUPPLIER_TAX_ID_INVALID');
        }

        return "{$partes[1]}-{$partes[2]}";
    }

    /** Dígitos de derecha a izquierda por 2, 3, 4…; el verificador es (11 − suma mod 11) mod 11, con 10 = K. */
    public static function verificador(string $numero): string
    {
        $suma = 0;
        foreach (str_split(strrev($numero)) as $i => $digito) {
            $suma += (int) $digito * ($i + 2);
        }
        $verificador = (11 - $suma % 11) % 11;

        return 10 === $verificador ? 'K' : (string) $verificador;
    }
}

<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Monedas en que se registra un monto (ISO 4217). Cada monto conserva la suya: no se convierte ni se suman monedas
 * distintas. La moneda local de cada sede la da su país (INV_PAIS.PAI_Moneda); USD y CHF se admiten en todas.
 * El frontend tiene la misma lista (utils/currency.ts) y la base la exige con un CHECK: cambie los tres juntos.
 */
final class Moneda
{
    public const array ADMITIDAS = ['GTQ', 'USD', 'CHF', 'PEN'];

    /** Siempre disponibles, sea cual sea el país de la sede. */
    public const array INTERNACIONALES = ['USD', 'CHF'];
}

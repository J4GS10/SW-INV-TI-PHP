<?php

declare(strict_types=1);

namespace App\GoodsReceipt\Domain;

use App\Dominio\ErrorDominio;

/**
 * Code of the purchase order that Purchasing writes in each email: «OC» + ISO country + two-digit year + four-digit
 * sequence (OCGT260007). Stored in one spelling: «oc gt 26 0007» and «OC-GT-26-0007» are the same order. The
 * orders themselves live in the email; one order may arrive in several receipts, so the code repeats.
 */
final readonly class PurchaseOrderCode
{
    private const string PATTERN = '/^OC([A-Z]{2})(\d{2})(\d{4})$/';

    private function __construct(public string $value, public string $country, public int $year)
    {
    }

    /** @throws ErrorDominio 400 PURCHASE_ORDER_INVALID when it does not follow OC + country + year + 4 digits */
    public static function of(string $text): self
    {
        $clean = strtoupper((string) preg_replace('/[\s.\-\/_]/', '', $text));
        if (1 !== preg_match(self::PATTERN, $clean, $parts)) {
            throw ErrorDominio::invalido('PURCHASE_ORDER_INVALID');
        }

        return new self($clean, $parts[1], 2000 + (int) $parts[2]);
    }

    /** @throws ErrorDominio 422 PURCHASE_ORDER_COUNTRY_MISMATCH when the order is not from the country of the site */
    public function requireCountry(?string $siteCountry): void
    {
        if (null !== $siteCountry && strtoupper($siteCountry) !== $this->country) {
            throw ErrorDominio::noProcesable('PURCHASE_ORDER_COUNTRY_MISMATCH');
        }
    }

    /** An order from another year is allowed (December's order arriving in January), but the screen warns. */
    public function yearDiffersFrom(string $receivedDate): bool
    {
        return (int) substr($receivedDate, 0, 4) !== $this->year;
    }
}

<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Documento de identidad de una persona: DPI/CUI en Guatemala, DNI en Perú, otro en los demás países. Se guarda
 * cifrado y con una huella para que no se repita; en pantalla solo se muestra `hint()`.
 */
final readonly class NationalId
{
    private function __construct(public string $country, public string $number)
    {
    }

    /** @throws ErrorDominio 400 NATIONAL_ID_INVALID si no es un documento válido de ese país */
    public static function of(string $country, string $number): self
    {
        $country = strtoupper(trim($country));
        $clean = strtoupper((string) preg_replace('/[\s.\-]/', '', $number));
        $valid = 1 === preg_match('/^[A-Z]{2}$/', $country) && match ($country) {
            'GT' => self::isCui($clean),
            'PE' => 1 === preg_match('/^\d{8}$/', $clean),
            default => 1 === preg_match('/^[A-Z0-9]{5,20}$/', $clean),
        };
        if (!$valid) {
            throw ErrorDominio::invalido('NATIONAL_ID_INVALID');
        }

        return new self($country, $clean);
    }

    /** Lo que identifica el documento, para calcular su huella. */
    public function key(): string
    {
        return "documento:{$this->country}:{$this->number}";
    }

    /**
     * Las cuatro cifras que se muestran. En el DPI son las últimas del número correlativo: las últimas del documento
     * son el departamento y el municipio, iguales para miles de personas.
     */
    public function hint(): string
    {
        return '•••• '.('GT' === $this->country ? substr($this->number, 4, 4) : substr($this->number, -3));
    }

    /** CUI: 8 cifras, dígito verificador (suma ponderada de 2 a 9, módulo 11), departamento (01-22) y municipio. */
    private static function isCui(string $number): bool
    {
        if (1 !== preg_match('/^\d{13}$/', $number)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 8; ++$i) {
            $sum += (int) $number[$i] * ($i + 2);
        }
        $department = (int) substr($number, 9, 2);

        return $sum % 11 === (int) $number[8] && $department >= 1 && $department <= 22 && (int) substr($number, 11, 2) >= 1;
    }
}

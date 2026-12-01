<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Phone number as two atomic parts: the country calling code (502) and the national number, digits only
 * (55551234). Its full form is E.164 (+50255551234), used to search and export; people read it as
 * «+502 5555 1234». The frontend keeps the same country table (utils/phone.ts): change both together.
 */
final readonly class Telefono
{
    public const string INVALIDO = 'PHONE_INVALID';
    /** Country assumed for a number written without one (the company is in Guatemala). */
    public const string PAIS_POR_DEFECTO = '502';

    /**
     * Calling code => [ISO countries, shortest and longest national number]. PHP turns these keys into
     * integers: look them up only through regla(), which rejects codes with a leading zero.
     *
     * @var array<int, array{0: list<string>, 1: int, 2: int}>
     */
    public const array PAISES = [
        '502' => [['GT'], 8, 8], '503' => [['SV'], 8, 8], '504' => [['HN'], 8, 8], '505' => [['NI'], 8, 8],
        '506' => [['CR'], 8, 8], '507' => [['PA'], 7, 8], '501' => [['BZ'], 7, 7], '52' => [['MX'], 10, 10],
        '1' => [['US', 'CA', 'DO', 'PR'], 10, 10], '53' => [['CU'], 8, 8], '57' => [['CO'], 10, 10], '58' => [['VE'], 10, 10],
        '593' => [['EC'], 8, 9], '51' => [['PE'], 8, 9], '591' => [['BO'], 8, 8], '56' => [['CL'], 9, 9],
        '54' => [['AR'], 10, 11], '598' => [['UY'], 8, 8], '595' => [['PY'], 9, 9], '55' => [['BR'], 10, 11],
        '34' => [['ES'], 9, 9], '39' => [['IT'], 6, 11], '41' => [['CH'], 9, 9], '49' => [['DE'], 6, 13],
        '33' => [['FR'], 9, 9], '44' => [['GB'], 10, 10], '351' => [['PT'], 9, 9], '31' => [['NL'], 9, 9],
        '32' => [['BE'], 8, 9], '43' => [['AT'], 7, 13], '353' => [['IE'], 7, 9], '86' => [['CN'], 11, 11],
        '81' => [['JP'], 9, 10], '82' => [['KR'], 9, 10], '91' => [['IN'], 10, 10], '972' => [['IL'], 8, 9],
    ];

    private function __construct(public string $pais, public string $numero)
    {
    }

    /** Why the pair cannot be a phone (PHONE_INVALID), or null if it can. */
    public static function problema(string $pais, string $numero): ?string
    {
        $regla = self::regla($pais);
        if (null === $regla || 1 !== preg_match('/^\d+$/', $numero)) {
            return self::INVALIDO;
        }
        $largo = \strlen($numero);

        return $largo < $regla[1] || $largo > $regla[2] ? self::INVALIDO : null;
    }

    /** @throws ErrorDominio PHONE_INVALID */
    public static function de(string $pais, string $numero): self
    {
        $pais = ltrim(trim($pais), '+');
        $numero = self::digitos($numero);
        if (null !== self::problema($pais, $numero)) {
            throw ErrorDominio::invalido(self::INVALIDO);
        }

        return new self($pais, $numero);
    }

    /**
     * Free text as it comes from Active Directory or an old record («+502 5555-1234», «(502) 55551234»,
     * «5555 1234», «0050255551234»). Without a country, `$paisPorDefecto` is assumed. Null if it does not fit
     * any known country: the caller decides what to do with it, nothing is cut.
     */
    public static function desdeTexto(?string $texto, string $paisPorDefecto = self::PAIS_POR_DEFECTO): ?self
    {
        $texto = trim((string) $texto);
        if ('' === $texto) {
            return null;
        }
        $digitos = self::digitos($texto);
        $internacional = str_starts_with($texto, '+') || str_starts_with($digitos, '00');
        if (str_starts_with($digitos, '00')) {
            $digitos = substr($digitos, 2);
        }
        if (!$internacional && null === self::problema($paisPorDefecto, $digitos)) {
            return new self($paisPorDefecto, $digitos);
        }
        // With a country (or «50255551234» written without the plus sign): the calling code that leaves a valid number.
        for ($largo = 3; $largo >= 1; --$largo) {
            $pais = substr($digitos, 0, $largo);
            $numero = substr($digitos, $largo);
            if (null !== self::regla($pais) && null === self::problema($pais, $numero)) {
                return new self($pais, $numero);
            }
        }

        return null;
    }

    /**
     * Checks and normalises the pair `{P}_Telefono_Pais` / `{P}_Telefono_Numero` of an entry (P = PER, PRV).
     * An empty number clears both. They travel together: a change of only one of them is rejected, because
     * a number without its country (or the other way round) would be ambiguous.
     *
     * @param array<string, mixed> $datos
     *
     * @return array<string, mixed>
     *
     * @throws ErrorDominio PHONE_INVALID
     */
    public static function normalizarCampos(array $datos, string $prefijo): array
    {
        $clavePais = "{$prefijo}_Telefono_Pais";
        $claveNumero = "{$prefijo}_Telefono_Numero";
        $hayPais = \array_key_exists($clavePais, $datos);
        $hayNumero = \array_key_exists($claveNumero, $datos);
        if (!$hayPais && !$hayNumero) {
            return $datos;
        }
        $numero = trim((string) ($datos[$claveNumero] ?? ''));
        if ('' === $numero) {
            return [...$datos, $clavePais => null, $claveNumero => null];
        }
        if (!$hayPais) {
            throw ErrorDominio::invalido(self::INVALIDO);
        }
        $telefono = self::de((string) ($datos[$clavePais] ?? ''), $numero);

        return [...$datos, $clavePais => $telefono->pais, $claveNumero => $telefono->numero];
    }

    /** +50255551234 */
    public function e164(): string
    {
        return '+'.$this->pais.$this->numero;
    }

    /** «+502 5555 1234»: the number in groups of four from the left. */
    public function internacional(): string
    {
        return '+'.$this->pais.' '.implode(' ', str_split($this->numero, 4));
    }

    /** Readable form of a stored E.164 value; the value itself if it does not parse. */
    public static function legible(?string $e164): string
    {
        if (null === $e164 || '' === $e164) {
            return '';
        }
        $telefono = self::desdeTexto($e164);

        return null === $telefono ? $e164 : $telefono->internacional();
    }

    /** @return array{0: list<string>, 1: int, 2: int}|null */
    private static function regla(string $pais): ?array
    {
        return 1 === preg_match('/^[1-9]\d{0,2}$/', $pais) ? (self::PAISES[(int) $pais] ?? null) : null;
    }

    private static function digitos(string $texto): string
    {
        return (string) preg_replace('/\D+/', '', $texto);
    }
}

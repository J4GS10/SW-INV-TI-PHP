<?php

declare(strict_types=1);

namespace App\Components\Domain;

/**
 * What makes two catalog components the same, whatever the spelling: «Intel Core i7-1185G7»,
 * «intel core I7 1185g7» and «Intel(R) Core i7 1185G7» are one component, and «11th Gen», «11.ª»
 * and «Gen 11» are one generation. The key is what the database keeps unique, so a duplicate cannot
 * be created by changing a capital letter, a space or a hyphen.
 */
final class ComponentKey
{
    private const array ACCENTS = ['Á' => 'A', 'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Î' => 'I', 'Ï' => 'I', 'Ó' => 'O', 'Ò' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
        'Ú' => 'U', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ñ' => 'N', 'Ç' => 'C'];

    /** Legal and trademark noise that is not part of the maker's name. */
    private const string MAKER_NOISE = '/\b(CORPORATION|CORP|INCORPORATED|INC|LIMITED|LTD|LLC|CO|SA|GMBH|TECHNOLOGIES|TECHNOLOGY)\b|\((R|TM|C)\)|[®™©]/u';

    /** Makers known by more than one name. */
    private const array MAKER_ALIASES = ['ADVANCEDMICRODEVICES' => 'AMD', 'HEWLETTPACKARD' => 'HP'];

    /** Words that only say what the part is: «Intel Core i7 processor» is «Intel Core i7». */
    private const string GENERIC_WORDS = '/\b(PROCESSOR|PROCESADOR|PROCESSORE|CPU|GPU|GRAPHICS|GRAFICOS|GRAFICA|SCHEDA|VIDEO)\b/u';

    /** The text with no case, accents, spaces or punctuation: what is compared. */
    public static function loose(string $text): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', self::upper($text));
    }

    public static function maker(string $maker): string
    {
        $key = self::loose((string) preg_replace(self::MAKER_NOISE, ' ', self::upper($maker)));

        return self::MAKER_ALIASES[$key] ?? $key;
    }

    /** The family without the maker in front of it or words such as «processor». */
    public static function family(string $family, string $maker): string
    {
        return self::withoutPrefix(self::loose((string) preg_replace(self::GENERIC_WORDS, ' ', self::upper($family))), self::maker($maker));
    }

    /** «11th Gen», «11.ª generación», «Gen 11» and «11» are the same generation; «23H2» stays as it is. */
    public static function generation(?string $generation): string
    {
        if (null === $generation) {
            return '';
        }
        $text = strtr(self::upper($generation), ['ª' => ' ', 'º' => ' ', '°' => ' ']);
        $text = (string) preg_replace('/\b(GENERATIONS|GENERATION|GENERACION|GENERAZIONE|GEN)\b\.?/u', ' ', $text);
        // English and Spanish ordinals: «11th», «3rd», «11va», «8va», «3ra», «10ma».
        $text = (string) preg_replace('/(\d+)\s*\.?\s*(ST|ND|RD|TH|RA|RO|DA|DO|TA|TO|MA|MO|VA|VO|NA|NO|A|O)\b/u', '$1', $text);

        return self::loose($text);
    }

    /** The exact model without the maker or the family's brand word in front: «Core i7-1185G7» and «i7-1185G7» are one model. */
    public static function model(?string $model, string $maker, string $family): string
    {
        if (null === $model || '' === trim($model)) {
            return '';
        }
        $key = self::withoutPrefix(self::loose((string) preg_replace(self::GENERIC_WORDS, ' ', self::upper($model))), self::maker($maker));
        // In the family «Core i7» only its first word («CORE») is dropped, never a word with a number.
        $first = self::loose((string) strtok(self::upper($family), ' -_/'));
        if ('' !== $first && 1 !== preg_match('/\d/', $first)) {
            $key = self::withoutPrefix($key, $first);
        }

        return $key;
    }

    /**
     * The unique key of a component within its specification type: maker and family, then the exact model if
     * there is one (it already says the generation, so «i7-1185G7» with or without «Gen 11» is one component),
     * else the generation. «Windows 10 Pro» and «Windows 11 Pro» differ by family.
     */
    public static function of(string $maker, string $family, ?string $generation, ?string $model): string
    {
        $modelKey = self::model($model, $maker, $family);
        $base = self::maker($maker).'|'.self::family($family, $maker);

        return '' !== $modelKey ? "{$base}|M|{$modelKey}" : "{$base}|G|".self::generation($generation);
    }

    /**
     * The name everyone sees and that the asset keeps as its value: maker, family, model and the generation
     * in brackets («Intel Core i7 (Gen 11)», «Intel Core i7-1185G7 (Gen 11)», «Microsoft Windows 11 Pro»).
     * The model replaces the family when it already starts with it, so «Core i7 Core i7-1185G7» never appears.
     */
    public static function displayName(string $maker, string $family, ?string $generation, ?string $model): string
    {
        $maker = self::clean($maker);
        $family = self::clean($family);
        $model = null === $model ? '' : self::clean($model);
        if ('' !== $maker && str_starts_with(self::loose($family), self::loose($maker))) {
            $family = trim(mb_substr($family, mb_strlen($maker)));
        }
        $body = $family;
        if ('' !== $model) {
            $words = explode(' ', $family);
            $last = array_pop($words);
            // «Core i7» + «i7-1185G7» is «Core i7-1185G7»; «GeForce RTX» + «RTX 3060» is «GeForce RTX 3060».
            $body = match (true) {
                str_starts_with(self::loose($model), self::loose($family)) => $model,
                '' !== self::loose($last) && str_starts_with(self::loose($model), self::loose($last)) => trim(implode(' ', $words).' '.$model),
                default => trim("{$family} {$model}"),
            };
        }
        $name = trim("{$maker} {$body}");
        $generationKey = self::generation($generation);
        if ('' !== $generationKey) {
            $name .= ctype_digit($generationKey) ? " (Gen {$generationKey})" : ' ('.self::clean((string) $generation).')';
        }

        return mb_substr($name, 0, 255);
    }

    /** Spaces collapsed, nothing around: what is stored in each field. */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function upper(string $text): string
    {
        return strtr(mb_strtoupper(trim($text)), self::ACCENTS);
    }

    private static function withoutPrefix(string $key, string $prefix): string
    {
        return '' !== $prefix && str_starts_with($key, $prefix) && \strlen($key) > \strlen($prefix) ? substr($key, \strlen($prefix)) : $key;
    }
}

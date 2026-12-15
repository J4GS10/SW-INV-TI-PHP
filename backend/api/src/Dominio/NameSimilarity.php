<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * Do two names probably mean the same thing? («Kingstom» and «Kingston», «Intelaf» and «Intelaf, S.A.»).
 * It only decides whether to ask the person: an exact repetition is refused elsewhere (App\Db\ClaveFlexible
 * and its unique indexes). Words with digits are codes: «T14» and «T15» are different things, never a typo.
 */
final class NameSimilarity
{
    private const array LEGAL_FORMS = ['sa', 'sac', 'saa', 'srl', 'eirl', 'ltda', 'cia', 'inc', 'corp', 'ltd', 'llc', 'spa', 'de', 'cv', 's', 'a'];

    /** @param bool $company also «Dell» and «Dell Technologies», and any legal form (S.A., Ltda.) */
    public static function names(string $a, string $b, bool $company = false): bool
    {
        return self::similar(self::split($a, $company), self::split($b, $company), $company);
    }

    /**
     * Every pair of a list that names() would find, preparing each name only once.
     *
     * @param list<string> $names
     *
     * @return list<array{0: int, 1: int}> positions in the list
     */
    public static function similarNames(array $names, bool $company = false): array
    {
        $split = array_map(static fn (string $n): array => self::split($n, $company), $names);

        return self::pairs($split, static fn (array $a, array $b): bool => self::similar($a, $b, $company));
    }

    /**
     * Every pair of a list that people() would find.
     *
     * @param list<array{0: string, 1: string, 2: string}> $people
     *
     * @return list<array{0: int, 1: int}> positions in the list
     */
    public static function similarPeople(array $people): array
    {
        return self::pairs(array_map(static fn (array $p): array => array_map(self::plain(...), $p), $people), self::samePerson(...));
    }

    /**
     * @template T of array<mixed>
     *
     * @param list<T>               $items
     * @param \Closure(T, T): bool $alike
     *
     * @return list<array{0: int, 1: int}>
     */
    private static function pairs(array $items, \Closure $alike): array
    {
        $pairs = [];
        for ($i = 0, $n = \count($items); $i < $n; ++$i) {
            for ($j = $i + 1; $j < $n; ++$j) {
                if ($alike($items[$i], $items[$j])) {
                    $pairs[] = [$i, $j];
                }
            }
        }

        return $pairs;
    }

    /**
     * @param array{0: list<string>, 1: list<string>} $a
     * @param array{0: list<string>, 1: list<string>} $b
     */
    private static function similar(array $a, array $b, bool $company): bool
    {
        [[$wordsA, $codesA], [$wordsB, $codesB]] = [$a, $b];
        if ($codesA !== $codesB || [] === $wordsA || [] === $wordsB) {
            return false;
        }
        // Word by word, so the rest of a long name does not hide a different one («Dell / Delta Technologies»).
        // One word more or less is a variant, not a typo.
        if (\count($wordsA) === \count($wordsB)
            && [] === array_filter(array_map(static fn (string $x, string $y): bool => !self::words($x, $y), $wordsA, $wordsB))) {
            return true;
        }
        $common = min(\count($wordsA), \count($wordsB));

        return $company && \array_slice($wordsA, 0, $common) === \array_slice($wordsB, 0, $common)
            && \strlen(implode('', \array_slice($wordsA, 0, $common))) >= 4;
    }

    /**
     * Same first name and first surname, allowing a typo; two different second surnames are two people.
     *
     * @param array{0: string, 1: string, 2: string} $a first name, first surname, second surname ('' if unknown)
     * @param array{0: string, 1: string, 2: string} $b
     */
    public static function people(array $a, array $b): bool
    {
        return self::samePerson(array_map(self::plain(...), $a), array_map(self::plain(...), $b));
    }

    /**
     * @param array{0: string, 1: string, 2: string} $a already plain
     * @param array{0: string, 1: string, 2: string} $b
     */
    private static function samePerson(array $a, array $b): bool
    {
        return self::words($a[0], $b[0]) && self::words($a[1], $b[1])
            && ('' === $a[2] || '' === $b[2] || self::words($a[2], $b[2]));
    }

    /** Equal, or a typo apart: one letter, two in long words; very short words must be equal. */
    private static function words(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $shortest = min(\strlen($a), \strlen($b));

        return $shortest >= 4 && abs(\strlen($a) - \strlen($b)) <= 2 && levenshtein($a, $b) <= ($shortest >= 8 ? 2 : 1);
    }

    /** @return array{0: list<string>, 1: list<string>} the words and, sorted, the codes (with digits) of a name */
    private static function split(string $name, bool $company): array
    {
        $words = $codes = [];
        // «S.A.» is one word: the dots do not separate.
        foreach (preg_split('/[\s,;\-_\/()&\'"]+/u', str_replace('.', '', $name), -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            $part = self::plain($part);
            if (1 === preg_match('/\d/', $part)) {
                $codes[] = $part;
            } elseif ('' !== $part) {
                $words[] = $part;
            }
        }
        if ($company) {
            $significant = array_values(array_filter($words, static fn (string $w): bool => !\in_array($w, self::LEGAL_FORMS, true)));
            $words = [] === $significant ? $words : $significant;
        }
        sort($codes);

        return [$words, $codes];
    }

    private static function plain(string $text): string
    {
        $parts = \Normalizer::normalize(trim($text), \Normalizer::FORM_D);

        return mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', false === $parts ? $text : $parts));
    }
}

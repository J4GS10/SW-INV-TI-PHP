<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Components\Domain\ComponentKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComponentKeyTest extends TestCase
{
    /** @return iterable<string, array{0: array{string, string, ?string, ?string}, 1: array{string, string, ?string, ?string}}> */
    public static function sameComponent(): iterable
    {
        yield 'case and spaces' => [['Intel', 'Core i7', '11', null], ['intel', 'core  I7', '11', null]];
        yield 'hyphen and joined' => [['Intel', 'Core i7', '11', null], ['INTEL', 'Core-i7', '11', null]];
        yield 'english ordinal' => [['Intel', 'Core i7', '11', null], ['Intel', 'Core i7', '11th Gen', null]];
        yield 'spanish ordinal' => [['Intel', 'Core i7', '11', null], ['Intel', 'Core i7', '11.ª generación', null]];
        yield 'spanish short ordinal' => [['Intel', 'Core i7', '11', null], ['Intel', 'Core i7', '11va', null]];
        yield 'gen first' => [['Intel', 'Core i7', '11', null], ['Intel', 'Core i7', 'Gen 11', null]];
        yield 'trademark and legal noise' => [['Intel', 'Core i7', '11', null], ['Intel(R) Corporation', 'Core i7', '11', null]];
        yield 'maker repeated in family' => [['Intel', 'Core i7', '11', null], ['Intel', 'Intel Core i7 processor', '11', null]];
        yield 'maker alias' => [['AMD', 'Ryzen 5', '5000 Series', null], ['Advanced Micro Devices, Inc.', 'Ryzen 5', '5000 series', null]];
        yield 'exact model with or without family word' => [['Intel', 'Core i7', '11', 'i7-1185G7'], ['Intel', 'Core i7', null, 'Core i7 1185g7']];
        yield 'accents' => [['Apple', 'GPU integrada', null, null], ['apple', 'GPU Integrada', null, null]];
    }

    /**
     * @param array{string, string, ?string, ?string} $a
     * @param array{string, string, ?string, ?string} $b
     */
    #[DataProvider('sameComponent')]
    public function testSpellingsOfTheSameComponentShareTheKey(array $a, array $b): void
    {
        self::assertSame(ComponentKey::of(...$a), ComponentKey::of(...$b));
    }

    public function testDifferentComponentsKeepDifferentKeys(): void
    {
        $keys = [
            ComponentKey::of('Intel', 'Core i7', '11', null),
            ComponentKey::of('Intel', 'Core i7', '12', null),
            ComponentKey::of('Intel', 'Core i5', '11', null),
            ComponentKey::of('Intel', 'Core i7', '11', 'i7-1185G7'),
            ComponentKey::of('Intel', 'Core i7', '11', 'i7-1165G7'),
            ComponentKey::of('Microsoft', 'Windows 10', null, 'Pro'),
            ComponentKey::of('Microsoft', 'Windows 11', null, 'Pro'),
            ComponentKey::of('Microsoft', 'Windows 11', null, 'Home'),
        ];
        self::assertSame($keys, array_values(array_unique($keys)));
    }

    public function testTheNameReadsLikeTheProduct(): void
    {
        self::assertSame('Intel Core i7 (Gen 11)', ComponentKey::displayName('Intel', 'Core i7', '11th Gen', null));
        self::assertSame('Intel Core i7-1185G7 (Gen 11)', ComponentKey::displayName('Intel', 'Core i7', '11', 'i7-1185G7'));
        self::assertSame('Intel Core i7-1185G7', ComponentKey::displayName('Intel', 'Intel Core i7', null, 'Core i7-1185G7'));
        self::assertSame('Microsoft Windows 11 Pro', ComponentKey::displayName('Microsoft', 'Windows 11', null, 'Pro'));
        self::assertSame('NVIDIA GeForce RTX 3060 (30 Series)', ComponentKey::displayName('NVIDIA', 'GeForce RTX', '30 Series', 'RTX 3060'));
        self::assertSame('AMD Ryzen 5 (5000 Series)', ComponentKey::displayName(' AMD ', 'Ryzen  5', '5000 Series', ''));
    }

    public function testLooseIgnoresCaseSpacesHyphensAndAccents(): void
    {
        self::assertSame(ComponentKey::loose('LPDDR4X'), ComponentKey::loose(' lpddr-4x '));
        self::assertSame('GRAFICA', ComponentKey::loose('Gráfica'));
    }
}

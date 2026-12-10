<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\NameSimilarity;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NameSimilarityTest extends TestCase
{
    #[TestWith(['Kingstom', 'Kingston', false, true])]
    #[TestWith(['Tecnologia', 'Tecnología', false, true])]
    #[TestWith(['Logitec', 'Logitech', false, true])]
    #[TestWith(['HP', 'LG', false, false])]
    #[TestWith(['ThinkPad T14', 'ThinkPad T15', false, false])]
    #[TestWith(['ThinkPad T14', 'ThinkPad T14s', false, false])]
    #[TestWith(['Latitud 5420', 'Latitude 5420', false, true])]
    #[TestWith(['Ventas', 'Compras', false, false])]
    #[TestWith(['Ventas', 'Ventas B', false, false])]
    #[TestWith(['Intelaf', 'INTELAF, S.A.', true, true])]
    #[TestWith(['Intelaf', 'INTELAF, S.A.', false, false])]
    #[TestWith(['Dell', 'Dell Technologies', true, true])]
    #[TestWith(['Dell Technologies', 'Delta Technologies', true, false])]
    #[TestWith(['3M', '3M Guatemala', true, false])]
    public function testNames(string $a, string $b, bool $company, bool $similar): void
    {
        self::assertSame([$similar, $similar], [NameSimilarity::names($a, $b, $company), NameSimilarity::names($b, $a, $company)]);
    }

    public function testPeople(): void
    {
        $jose = ['José', 'Pérez', 'López'];
        self::assertTrue(NameSimilarity::people($jose, ['Jose', 'Peres', '']));
        self::assertTrue(NameSimilarity::people($jose, ['Jose', 'Perez', 'Lopes']));
        self::assertFalse(NameSimilarity::people($jose, ['Jose', 'Perez', 'Ramírez']));
        self::assertFalse(NameSimilarity::people($jose, ['Ana', 'Pérez', 'López']));
    }
}

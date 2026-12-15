<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\DataQuality\Domain\DuplicateKind;
use App\DataQuality\Domain\QualityRecord;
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

    public function testAListFindsTheSamePairsAsComparingOneByOne(): void
    {
        $names = ['Intelaf', 'Dell', 'INTELAF, S.A.', 'Kingston', 'Dell Technologies', 'Kingstom', '3M'];
        self::assertSame([[0, 2], [1, 4], [3, 5]], NameSimilarity::similarNames($names, true));
        self::assertSame([[3, 5]], NameSimilarity::similarNames($names));
        self::assertSame([[0, 2]], NameSimilarity::similarPeople([['José', 'Pérez', 'López'], ['Ana', 'Pérez', 'López'], ['Jose', 'Peres', '']]));
    }

    public function testTheDeactivatedOrTheNewestRecordIsMergedIntoTheOther(): void
    {
        $record = static fn (string $id, string $name, bool $active = true, string $group = '', ?int $type = null): QualityRecord => new QualityRecord($id, $name, null, $active, $group, $type);
        $ids = static fn (DuplicateKind $kind, QualityRecord ...$records): array => array_map(static fn (array $p): array => [$p[0]->id, $p[1]->id], $kind->pairs(array_values($records)));

        self::assertSame([['10', '9']], $ids(DuplicateKind::Brand, $record('9', 'Kingston'), $record('10', 'Kingstom')));
        self::assertSame([['9', '10']], $ids(DuplicateKind::Brand, $record('9', 'Kingston', false), $record('10', 'Kingstom')));
        self::assertSame([], $ids(DuplicateKind::Brand, $record('9', 'Kingston', false), $record('10', 'Kingstom', false)), 'Two deactivated ones bother nobody.');
        // Models are merged within their brand and their asset type.
        self::assertSame([], $ids(DuplicateKind::Model, $record('1', 'Latitude', group: '1'), $record('2', 'Latitud', group: '2')));
        self::assertSame([], $ids(DuplicateKind::Model, $record('1', 'Latitude', type: 1), $record('2', 'Latitud', type: 2)));
        self::assertSame([['2', '1']], $ids(DuplicateKind::Model, $record('1', 'Latitude', type: 1), $record('2', 'Latitud')));
    }
}

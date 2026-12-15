<?php

declare(strict_types=1);

namespace App\DataQuality\Domain;

use App\Dominio\NameSimilarity;
use App\Dominio\Roles;

/** What may be registered twice, and who merges it. The same names that are compared before creating one. */
enum DuplicateKind: string
{
    case Supplier = 'supplier';
    case Brand = 'brand';
    case Model = 'model';
    case Component = 'component';
    case Person = 'person';

    /** Purchasing keeps the suppliers; IT, the rest. */
    public function allows(string $role): bool
    {
        return $role === (self::Supplier === $this ? Roles::COMPRAS : Roles::ADMIN_TI);
    }

    /**
     * The pairs that look like the same record, each one with the record to merge first: the deactivated one or,
     * between two active ones, the newest. Two deactivated records bother nobody.
     *
     * @param list<QualityRecord> $records
     *
     * @return list<array{0: QualityRecord, 1: QualityRecord}>
     */
    public function pairs(array $records): array
    {
        $byGroup = [];
        foreach ($records as $record) {
            $byGroup[$record->group][] = $record;
        }
        $pairs = [];
        foreach ($byGroup as $group) {
            $similar = self::Person === $this
                ? NameSimilarity::similarPeople(array_map(static fn (QualityRecord $r): array => $r->person ?? [$r->name, '', ''], $group))
                : NameSimilarity::similarNames(array_map(static fn (QualityRecord $r): string => $r->name, $group), self::Supplier === $this || self::Brand === $this);
            foreach ($similar as [$i, $j]) {
                [$a, $b] = [$group[$i], $group[$j]];
                if ((!$a->active && !$b->active) || (null !== $a->type && null !== $b->type && $a->type !== $b->type)) {
                    continue;
                }
                $pairs[] = $a->active !== $b->active ? ($a->active ? [$b, $a] : [$a, $b])
                    : (strnatcmp($a->id, $b->id) > 0 ? [$a, $b] : [$b, $a]);
            }
        }

        return $pairs;
    }
}

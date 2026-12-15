<?php

declare(strict_types=1);

namespace App\DataQuality\Application;

use App\DataQuality\Domain\DuplicateKind;
use App\DataQuality\Domain\QualityCheck;
use App\DataQuality\Domain\QualityRecord;
use App\DataQuality\Infrastructure\QualityStore;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Network\Application\NetworkRanges;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;

/**
 * What is left to put in order, for whoever can do it: each role gets its own checks within its sites and, with global
 * scope (merging moves records of every site), the records that look registered twice.
 *
 * A pair that is not the same record is set aside for everybody with «Son distintos». It comes back if one of the two
 * changes its name, or if somebody restores it.
 *
 * @phpstan-type Side array{id: string, name: string, detail: ?string, active: bool}
 * @phpstan-type Pair array{kind: string, from: Side, into: Side}
 */
final readonly class DataQuality
{
    private const int MAX_ITEMS = 100;

    public function __construct(
        private QualityStore $store,
        private NetworkRanges $ranges,
        private Alcance $scope,
        private Transaccion $transaction,
        private GobiernoRepositorio $audit,
    ) {
    }

    /**
     * @return array{
     *     pending: int,
     *     checks: list<array{key: string, severity: string, total: int, items: list<array{type: string, id: string, title: string, detail: ?string}>}>,
     *     duplicates: list<array{kind: string, total: int, pairs: list<Pair>}>,
     *     set_aside: list<array{kind: string, from: Side, into: Side, by: string, at: ?string}>
     * }
     */
    public function forRole(string $role): array
    {
        [$checks, $duplicates, $setAside, $pending] = [[], [], [], 0];
        foreach (QualityCheck::cases() as $check) {
            if (!$check->allows($role)) {
                continue;
            }
            $found = QualityCheck::IpOutOfRange === $check ? $this->outOfRange() : $this->store->found($check, self::MAX_ITEMS);
            $checks[] = ['key' => $check->value, 'severity' => $check->severity(), ...$found];
            $pending += 'low' === $check->severity() ? 0 : $found['total'];
        }
        foreach ($this->kindsOf($role) as $kind) {
            [$open, $aside] = $this->pairs($kind);
            $pending += \count($open);
            $duplicates[] = ['kind' => $kind->value, 'total' => \count($open), 'pairs' => array_map(
                static fn (array $p): array => ['kind' => $kind->value, 'from' => self::side($p[0]), 'into' => self::side($p[1])], \array_slice($open, 0, self::MAX_ITEMS))];
            foreach ($aside as [$from, $into, $by, $at]) {
                $setAside[] = ['kind' => $kind->value, 'from' => self::side($from), 'into' => self::side($into), 'by' => $by, 'at' => $at];
            }
        }

        return ['pending' => $pending, 'checks' => $checks, 'duplicates' => $duplicates, 'set_aside' => $setAside];
    }

    /** «Son distintos»: the pair stops being shown to everybody. */
    public function markDistinct(string $kind, string $one, string $other, string $role, string $user, ?string $ip): void
    {
        $kind = $this->kind($kind, $role);
        [$open] = $this->pairs($kind);
        foreach ($open as [$a, $b]) {
            if ([$a->id, $b->id] === [$one, $other] || [$b->id, $a->id] === [$one, $other]) {
                [$first, $second] = self::ordered($a, $b);
                $this->transaction->ejecutar(function () use ($kind, $first, $second, $user, $ip): void {
                    $this->store->saveDistinct($kind, self::key($first), self::key($second), self::digest($first, $second), $user);
                    $this->audit->registrarAuditoria('DUPLICATE_SET_ASIDE', 'CAT_DISTINCT_PAIR', ['kind' => $kind->value, 'first' => $first->id, 'first_name' => $first->name,
                        'second' => $second->id, 'second_name' => $second->name], $user, $ip);
                });

                return;
            }
        }
        throw ErrorDominio::noEncontrado('DUPLICATE_PAIR_NOT_FOUND');
    }

    /** Shows again a pair that was set aside. */
    public function restore(string $kind, string $one, string $other, string $role, string $user, ?string $ip): void
    {
        $kind = $this->kind($kind, $role);
        [$first, $second] = [str_replace('-', '', $one), str_replace('-', '', $other)];
        if (strcmp($first, $second) > 0) {
            [$first, $second] = [$second, $first];
        }
        $this->transaction->ejecutar(function () use ($kind, $first, $second, $user, $ip): void {
            if (!$this->store->deleteDistinct($kind, $first, $second)) {
                throw ErrorDominio::noEncontrado('DUPLICATE_PAIR_NOT_FOUND');
            }
            $this->audit->registrarAuditoria('DUPLICATE_RESTORED', 'CAT_DISTINCT_PAIR', ['kind' => $kind->value, 'first' => $first, 'second' => $second], $user, $ip);
        });
    }

    /**
     * How much each person has left to put in order, for the weekly digest. It runs in system mode, so it reads
     * everything once and each person is counted by their role and sites.
     *
     * @return \Closure(string, list<int>|null): array<string, int> (role, sites; null is global) => check or «duplicates» => how many
     */
    public function counter(): \Closure
    {
        if (null !== $this->scope->actual()) {
            throw new \LogicException('The digest counts every site: it only runs in system mode.');
        }
        $bySite = [];
        foreach (QualityCheck::cases() as $check) {
            if ('low' !== $check->severity()) {
                $bySite[$check->value] = QualityCheck::IpOutOfRange === $check
                    ? array_map(static fn (array $a): array => ['site' => $a['site'], 'total' => 1], $this->addressesOutOfRange())
                    : $this->store->countBySite($check);
            }
        }
        $pairs = [];
        foreach (DuplicateKind::cases() as $kind) {
            $pairs[$kind->value] = \count($this->pairs($kind)[0]);
        }

        return static function (string $role, ?array $sites) use ($bySite, $pairs): array {
            $counts = [];
            foreach ($bySite as $key => $rows) {
                $check = QualityCheck::from($key);
                if ($check->allows($role)) {
                    $counts[$key] = array_sum(array_column(array_filter($rows, static fn (array $r): bool => null === $sites || !$check->hasSite()
                        || \in_array($r['site'], $sites, true)), 'total'));
                }
            }
            foreach ($pairs as $key => $total) {
                if (null === $sites && DuplicateKind::from($key)->allows($role)) {
                    $counts['duplicates'] = ($counts['duplicates'] ?? 0) + $total;
                }
            }

            return array_filter($counts);
        };
    }

    /** @return list<DuplicateKind> merging moves records of every site: without global scope there is nothing to show */
    private function kindsOf(string $role): array
    {
        return null !== $this->scope->sedesVisibles() ? []
            : array_values(array_filter(DuplicateKind::cases(), static fn (DuplicateKind $k): bool => $k->allows($role)));
    }

    private function kind(string $kind, string $role): DuplicateKind
    {
        $this->scope->exigirGlobal();
        $found = DuplicateKind::tryFrom($kind) ?? throw ErrorDominio::noEncontrado('DUPLICATE_PAIR_NOT_FOUND');

        // Somebody else's catalogue: for this role, that pair does not exist.
        return $found->allows($role) ? $found : throw ErrorDominio::noEncontrado('DUPLICATE_PAIR_NOT_FOUND');
    }

    /** @return array{0: list<array{0: QualityRecord, 1: QualityRecord}>, 1: list<array{0: QualityRecord, 1: QualityRecord, 2: string, 3: ?string}>} to review and set aside */
    private function pairs(DuplicateKind $kind): array
    {
        $known = $this->store->setAside($kind);
        [$open, $aside] = [[], []];
        foreach ($kind->pairs($this->store->records($kind)) as [$from, $into]) {
            [$first, $second] = self::ordered($from, $into);
            $mark = $known[self::key($first).'|'.self::key($second)] ?? null;
            if (null !== $mark && hash_equals($mark['digest'], self::digest($first, $second))) {
                $aside[] = [$from, $into, $mark['by'], $mark['at']];
            } else {
                $open[] = [$from, $into];
            }
        }

        return [$open, $aside];
    }

    /** @return array{total: int, items: list<array{type: string, id: string, title: string, detail: ?string}>} */
    private function outOfRange(): array
    {
        $found = $this->addressesOutOfRange();

        return ['total' => \count($found), 'items' => array_map(static fn (array $a): array => ['type' => 'asset', 'id' => $a['asset'], 'title' => $a['code'], 'detail' => $a['ip']],
            \array_slice($found, 0, self::MAX_ITEMS))];
    }

    /** @return list<array{asset: string, code: string, ip: string, site: ?int}> */
    private function addressesOutOfRange(): array
    {
        $outside = $this->ranges->checker();

        return array_values(array_filter($this->store->addresses(), static fn (array $a): bool => $outside($a['site'], $a['ip'])));
    }

    /** @return Side */
    private static function side(QualityRecord $r): array
    {
        return ['id' => $r->id, 'name' => $r->name, 'detail' => $r->detail, 'active' => $r->active];
    }

    /** @return array{0: QualityRecord, 1: QualityRecord} always the same order, whoever is merged into whom */
    private static function ordered(QualityRecord $a, QualityRecord $b): array
    {
        return strcmp(self::key($a), self::key($b)) <= 0 ? [$a, $b] : [$b, $a];
    }

    private static function key(QualityRecord $r): string
    {
        return str_replace('-', '', $r->id);
    }

    private static function digest(QualityRecord $first, QualityRecord $second): string
    {
        return hash('sha256', json_encode([$first->name, $second->name], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }
}

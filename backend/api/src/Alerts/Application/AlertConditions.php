<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Accounting\Application\ValuationLines;
use App\Accounting\Infrastructure\ValuationStore;
use App\Alerts\Domain\AlertKind;
use App\Alerts\Domain\Condition;
use App\Alerts\Domain\StockRules;
use App\Alerts\Domain\ThresholdKey;
use App\Alerts\Domain\Thresholds;
use App\Alerts\Infrastructure\AlertStore;

/**
 * What is below its threshold right now, kind by kind. Read in system mode (every site): who may
 * see each alert is decided when it is delivered.
 */
final readonly class AlertConditions
{
    public function __construct(private AlertStore $store, private ValuationStore $valuations)
    {
    }

    /**
     * @param int|null $only             a single consumable or cartridge (right after a movement)
     * @param int      $depreciationLead months ahead to watch the end of depreciation (largest lead asked for)
     *
     * @return array<string, Condition> by key
     */
    public function current(AlertKind $kind, Thresholds $thresholds, \DateTimeImmutable $today, ?int $only = null, int $depreciationLead = 3): array
    {
        $day = $today->format('Y-m-d');
        $sites = fn (): array => $this->store->siteNames();
        $list = match ($kind) {
            AlertKind::CONSUMABLE_LOW => $this->consumables($only),
            AlertKind::INK_LOW => $this->ink($only),
            AlertKind::LICENSE_SEATS => $this->licenseSeats($thresholds),
            AlertKind::LICENSE_EXPIRING => $this->licenseExpiring($thresholds, $day, $today),
            AlertKind::WARRANTY_EXPIRING => $this->warranties($thresholds, $today, $sites()),
            AlertKind::LOAN_OVERDUE => $this->loans($thresholds, $today),
            AlertKind::TICKET_STALE => $this->tickets($thresholds, $today),
            AlertKind::DEPRECIATION_ENDING => $this->depreciation($today, $depreciationLead, $sites()),
            AlertKind::MODEL_END_OF_SUPPORT => $this->endOfSupport($thresholds, $today, $sites()),
            AlertKind::ASSET_TOO_OLD => $this->tooOld($thresholds, $today, $sites()),
        };
        $out = [];
        foreach ($list as $c) {
            $out[$c->key()] = $c;
        }

        return $out;
    }

    /** @return list<Condition> */
    private function consumables(?int $only): array
    {
        $out = [];
        foreach ($this->store->consumables($only) as $c) {
            if (StockRules::isLow($c['stock'], $c['minimum'])) {
                $out[] = new Condition(AlertKind::CONSUMABLE_LOW, 'CON:'.$c['id'], $c['site'],
                    ['name' => $c['name'], 'stock' => $c['stock'], 'minimum' => $c['minimum'], 'unit' => $c['unit']],
                    ['codigo' => $c['name'], 'stock_actual' => $c['stock'], 'stock_minimo' => $c['minimum'], 'unidad' => $c['unit'] ?? '', 'categoria' => '']);
            }
        }

        return $out;
    }

    /** @return list<Condition> */
    private function ink(?int $only): array
    {
        $out = [];
        foreach ($this->store->installedCartridges($only) as $c) {
            if (StockRules::inkLow($c['level'], $c['alert'])) {
                $p = ['asset' => $c['asset'], 'consumable' => $c['consumable'], 'level' => $c['level'], 'alert' => $c['alert']];
                $out[] = new Condition(AlertKind::INK_LOW, 'INK:'.$c['id'], $c['site'], $p, $p);
            }
        }

        return $out;
    }

    /** @return list<Condition> */
    private function licenseSeats(Thresholds $t): array
    {
        $out = [];
        foreach ($this->store->licenses() as $l) {
            $percent = (int) $t->value(ThresholdKey::LICENSE_SEATS_PERCENT, null, $l['id']);
            if (StockRules::seatsExhausted($l['used'], $l['total'], $percent)) {
                $p = ['name' => $l['name'], 'used' => $l['used'], 'total' => $l['total'], 'percent' => $percent];
                $out[] = new Condition(AlertKind::LICENSE_SEATS, 'LIC:'.$l['id'], null, $p, $p);
            }
        }

        return $out;
    }

    /** @return list<Condition> */
    private function licenseExpiring(Thresholds $t, string $day, \DateTimeImmutable $today): array
    {
        $out = [];
        foreach ($this->store->licenses() as $l) {
            if (null === $l['expires_on']) {
                continue;
            }
            $days = (int) $t->value(ThresholdKey::LICENSE_EXPIRING_DAYS, null, $l['id']);
            if ($l['expires_on'] <= $today->modify("+{$days} days")->format('Y-m-d')) {
                $p = ['name' => $l['name'], 'date' => $l['expires_on'], 'expired' => $l['expires_on'] < $day];
                $out[] = new Condition(AlertKind::LICENSE_EXPIRING, 'LEX:'.$l['id'], null, $p, $p);
            }
        }

        return $out;
    }

    /**
     * Grouped by site and month: one alert says "4 warranties end in January at site X".
     *
     * @param array<int, string> $sites
     *
     * @return list<Condition>
     */
    private function warranties(Thresholds $t, \DateTimeImmutable $today, array $sites): array
    {
        $groups = [];
        foreach ($this->store->warrantiesEnding($today->format('Y-m-d'), (int) $t->max(ThresholdKey::WARRANTY_DAYS)) as $w) {
            $days = (int) $t->value(ThresholdKey::WARRANTY_DAYS, $w['site']);
            if ($w['ends_on'] > $today->modify("+{$days} days")->format('Y-m-d')) {
                continue;
            }
            $groups[($w['site'] ?? 0).':'.substr($w['ends_on'], 0, 7)][] = $w + ['days' => $days];
        }
        $out = [];
        foreach ($groups as $key => $items) {
            [$site, $month] = explode(':', $key);
            $site = '0' === $site ? null : (int) $site;
            usort($items, static fn (array $a, array $b): int => strcmp($a['ends_on'], $b['ends_on']));
            $p = ['site' => null === $site ? null : ($sites[$site] ?? (string) $site), 'month' => $month, 'count' => \count($items), 'first' => $items[0]['ends_on']];
            $out[] = new Condition(AlertKind::WARRANTY_EXPIRING, "WAR:{$key}", $site, $p, ['total' => \count($items), 'dias' => $items[0]['days'],
                'items' => array_map(static fn (array $i): array => ['codigo' => $i['code'], 'fin' => $i['ends_on'], 'estado' => 'Por vencer',
                    'dias' => (int) $today->diff(new \DateTimeImmutable($i['ends_on']))->days], $items)]);
        }

        return $out;
    }

    /** @return list<Condition> */
    private function loans(Thresholds $t, \DateTimeImmutable $today): array
    {
        $out = [];
        foreach ($this->store->overdueLoans($today->format('Y-m-d')) as $l) {
            $grace = (int) $t->value(ThresholdKey::LOAN_GRACE_DAYS, $l['site']);
            if ($l['due_on'] < $today->modify("-{$grace} days")->format('Y-m-d')) {
                $p = ['asset' => $l['code'], 'date' => $l['due_on']];
                $out[] = new Condition(AlertKind::LOAN_OVERDUE, 'LOAN:'.$l['id'], $l['site'], $p, $p);
            }
        }

        return $out;
    }

    /** @return list<Condition> */
    private function tickets(Thresholds $t, \DateTimeImmutable $today): array
    {
        $out = [];
        foreach ($this->store->openTickets() as $m) {
            $days = (int) $t->value(ThresholdKey::TICKET_STALE_DAYS, $m['site']);
            $age = (int) (new \DateTimeImmutable($m['opened_on']))->diff($today)->days;
            if ($age >= $days) {
                $p = ['asset' => $m['code'], 'since' => $m['opened_on'], 'days' => $days];
                $out[] = new Condition(AlertKind::TICKET_STALE, 'TKT:'.$m['id'], $m['site'], $p, $p);
            }
        }

        return $out;
    }

    /**
     * Assets whose depreciation ends within the horizon (one alert per site and month, due at the end
     * of that month so each person is warned with their own lead) and those that ended in the last
     * month (the "it is complete" warning, for everyone who asked for the kind).
     *
     * @param array<int, string> $sites
     *
     * @return list<Condition>
     */
    private function depreciation(\DateTimeImmutable $today, int $lead, array $sites): array
    {
        $horizon = $today->modify("+{$lead} months")->format('Y-m-d');
        $recent = $today->modify('-1 month')->format('Y-m-d');
        $day = $today->format('Y-m-d');
        $groups = [];
        foreach ($this->valuations->onTheBooks($day, null) as $row) {
            [$line] = ValuationLines::line($row, $today);
            $ends = $line['fully_depreciated_on'];
            if (!\is_string($ends) || $ends > $horizon || $ends < $recent) {
                continue;
            }
            $done = $ends <= $day ? 'done' : 'soon';
            $site = null === $row['SITE_ID'] ? 0 : (int) $row['SITE_ID'];
            $groups["{$done}:{$site}:".substr($ends, 0, 7)][] = $ends;
        }
        $out = [];
        foreach ($groups as $key => $dates) {
            [$done, $site, $month] = explode(':', $key);
            $site = 0 === (int) $site ? null : (int) $site;
            $p = ['site' => null === $site ? null : ($sites[$site] ?? (string) $site), 'month' => $month, 'count' => \count($dates), 'done' => 'done' === $done];
            $due = 'done' === $done ? null : (new \DateTimeImmutable($month.'-01'))->modify('last day of this month')->format('Y-m-d');
            $out[] = new Condition(AlertKind::DEPRECIATION_ENDING, ('done' === $done ? 'DEPDONE:' : 'DEP:').($site ?? 0).':'.$month, $site, $p, $p, $due);
        }

        return $out;
    }

    /**
     * @param array<int, string> $sites
     *
     * @return list<Condition>
     */
    private function endOfSupport(Thresholds $t, \DateTimeImmutable $today, array $sites): array
    {
        $days = (int) $t->value(ThresholdKey::MODEL_EOS_DAYS);
        $limit = $today->modify("+{$days} days")->format('Y-m-d');
        $out = [];
        foreach ($this->store->modelsWithEndOfSupport() as $m) {
            if ($m['ends_on'] > $limit) {
                continue;
            }
            $p = ['model' => $m['name'], 'date' => $m['ends_on'], 'site' => null === $m['site'] ? null : ($sites[$m['site']] ?? (string) $m['site']),
                'count' => $m['assets'], 'past' => $m['ends_on'] < $today->format('Y-m-d')];
            $out[] = new Condition(AlertKind::MODEL_END_OF_SUPPORT, 'EOS:'.$m['model'].':'.($m['site'] ?? 0), $m['site'], $p, $p);
        }

        return $out;
    }

    /**
     * @param array<int, string> $sites
     *
     * @return list<Condition>
     */
    private function tooOld(Thresholds $t, \DateTimeImmutable $today, array $sites): array
    {
        $types = $this->store->assetTypeNames();
        $out = [];
        foreach ($t->bySubject(ThresholdKey::ASSET_MAX_AGE_YEARS) as $type => $years) {
            $boughtBy = $today->modify("-{$years} years")->format('Y-m-d');
            foreach ($this->store->oldAssets($type, $boughtBy) as $g) {
                $p = ['type' => $types[$type] ?? (string) $type, 'years' => $years, 'site' => null === $g['site'] ? null : ($sites[$g['site']] ?? (string) $g['site']),
                    'count' => $g['assets']];
                $out[] = new Condition(AlertKind::ASSET_TOO_OLD, "AGE:{$type}:".($g['site'] ?? 0), $g['site'], $p, $p);
            }
        }

        return $out;
    }
}

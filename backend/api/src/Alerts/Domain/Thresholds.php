<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * The thresholds in force: the most specific value wins (subject, then site, then global), and
 * without any the default of the key. Built once per evaluation from ALR_THRESHOLD.
 */
final readonly class Thresholds
{
    /** @var array<string, int> "key|site|subject" => value */
    private array $values;

    /** @param list<array{key: string, site: ?int, subject: ?int, value: int}> $rows */
    public function __construct(array $rows)
    {
        $values = [];
        foreach ($rows as $r) {
            $values[$r['key'].'|'.($r['site'] ?? 0).'|'.($r['subject'] ?? 0)] = $r['value'];
        }
        $this->values = $values;
    }

    public function value(ThresholdKey $key, ?int $site = null, ?int $subject = null): ?int
    {
        if (null !== $subject && isset($this->values["{$key->value}|0|{$subject}"])) {
            return $this->values["{$key->value}|0|{$subject}"];
        }
        if ($key->subjectOnly()) {
            return null;
        }
        if (null !== $site && isset($this->values["{$key->value}|{$site}|0"])) {
            return $this->values["{$key->value}|{$site}|0"];
        }

        return $this->values["{$key->value}|0|0"] ?? $key->defaultValue();
    }

    /** Largest value in force for a key across sites (to read the data once). */
    public function max(ThresholdKey $key): ?int
    {
        $max = $this->value($key);
        foreach ($this->values as $k => $v) {
            if (str_starts_with($k, $key->value.'|')) {
                $max = max($max ?? 0, $v);
            }
        }

        return $max;
    }

    /** @return array<int, int> subject => value, for keys set per subject */
    public function bySubject(ThresholdKey $key): array
    {
        $out = [];
        foreach ($this->values as $k => $v) {
            [$name, $site, $subject] = explode('|', $k);
            if ($name === $key->value && '0' === $site && '0' !== $subject) {
                $out[(int) $subject] = $v;
            }
        }

        return $out;
    }
}

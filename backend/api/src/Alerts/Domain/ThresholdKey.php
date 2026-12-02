<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * Thresholds kept in ALR_THRESHOLD. A value applies globally (no site, no subject), to one site
 * (overrides the global one there) or to one subject (a licence or an asset type). Consumable and
 * ink minimums live on the consumable itself and the end of support on the model.
 */
enum ThresholdKey: string
{
    case LICENSE_SEATS_PERCENT = 'license_seats_percent';
    case LICENSE_EXPIRING_DAYS = 'license_expiring_days';
    case WARRANTY_DAYS = 'warranty_days';
    case LOAN_GRACE_DAYS = 'loan_grace_days';
    case TICKET_STALE_DAYS = 'ticket_stale_days';
    case MODEL_EOS_DAYS = 'model_eos_days';
    case ASSET_MAX_AGE_YEARS = 'asset_max_age_years';

    /** Value when nobody set one; null means "not watched until someone sets it". */
    public function defaultValue(): ?int
    {
        return match ($this) {
            self::LICENSE_SEATS_PERCENT => 80,
            self::LICENSE_EXPIRING_DAYS => 60,
            self::WARRANTY_DAYS => 90,
            self::LOAN_GRACE_DAYS => 0,
            self::TICKET_STALE_DAYS => 15,
            self::MODEL_EOS_DAYS => 90,
            self::ASSET_MAX_AGE_YEARS => null,
        };
    }

    /** @return array{0: int, 1: int} accepted range */
    public function range(): array
    {
        return match ($this) {
            self::LICENSE_SEATS_PERCENT => [1, 100],
            self::LICENSE_EXPIRING_DAYS, self::WARRANTY_DAYS, self::MODEL_EOS_DAYS => [1, 730],
            self::LOAN_GRACE_DAYS => [0, 60],
            self::TICKET_STALE_DAYS => [1, 365],
            self::ASSET_MAX_AGE_YEARS => [1, 30],
        };
    }

    /** Per site: technicians set it for their own sites. Otherwise global, ADMIN_TI only. */
    public function bySite(): bool
    {
        return \in_array($this, [self::WARRANTY_DAYS, self::LOAN_GRACE_DAYS, self::TICKET_STALE_DAYS], true);
    }

    /** What THR_Subject points to, if the key takes one. */
    public function subject(): ?string
    {
        return match ($this) {
            self::LICENSE_SEATS_PERCENT, self::LICENSE_EXPIRING_DAYS => 'license',
            self::ASSET_MAX_AGE_YEARS => 'asset_type',
            default => null,
        };
    }

    /** Only per subject: no global value makes sense (an age limit depends on the kind of equipment). */
    public function subjectOnly(): bool
    {
        return self::ASSET_MAX_AGE_YEARS === $this;
    }

    public function accepts(int $value): bool
    {
        [$min, $max] = $this->range();

        return $value >= $min && $value <= $max;
    }
}

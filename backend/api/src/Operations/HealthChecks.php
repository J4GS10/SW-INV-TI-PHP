<?php

declare(strict_types=1);

namespace App\Operations;

use App\Dominio\Reloj;
use App\Operations\Ports\SystemState;

/**
 * Looks at the system's own state and says what is wrong, with no side effects. The thresholds are here;
 * the facts about the data come through SystemState.
 */
final readonly class HealthChecks
{
    private const float MIN_FREE_DISK_RATIO = 0.10;
    private const int BACKUP_MAX_AGE_HOURS = 3;
    private const string EMAIL_MAX_WAIT = '-30 minutes';
    /** Time to clean up or to move to a licensed edition before Oracle XE refuses new data. */
    private const float MAX_DATABASE_RATIO = 0.80;
    /** Nobody approves their own request: fewer than this and requests wait for ever. */
    private const int MIN_IT_ADMINISTRATORS = 2;

    public function __construct(private SystemState $state, private SystemResources $resources)
    {
    }

    /** @return array<string, array<string, int|string>> problem code => details; a code that is absent is healthy */
    public function run(): array
    {
        $reading = $this->resources->read();

        return array_filter([
            OperationalAlerts::BACKUP_STALE => self::staleBackup($reading),
            OperationalAlerts::BACKUP_NO_REPLICA => self::missingReplica($reading),
            OperationalAlerts::BACKUP_REPLICA_FAILING => $reading->replicaFailing ? ['location' => 'second_copy'] : null,
            OperationalAlerts::DISK_LOW => self::lowDisk($reading),
            OperationalAlerts::DATABASE_NEAR_LIMIT => self::databaseNearLimit($reading),
            OperationalAlerts::EMAIL_QUEUE_STUCK => $this->stuckEmail(),
            OperationalAlerts::COUNT_CLOSE_STUCK => $this->stuckCount(),
            OperationalAlerts::IT_ADMIN_SINGLE => $this->tooFewApprovers(),
            OperationalAlerts::SITE_APPROVER_SINGLE => $this->sitesWithoutSecondApprover(),
            OperationalAlerts::AUDIT_SEAL_BROKEN => $this->brokenSeals(),
            OperationalAlerts::TEST_ACCOUNTS_ACTIVE => $this->testAccounts(),
        ], static fn (?array $problem): bool => null !== $problem);
    }

    /** @return array<string, int|string>|null */
    private static function staleBackup(ResourceReading $reading): ?array
    {
        if (!$reading->backupsHere) {
            return null;
        }
        if (null === $reading->lastBackupAt) {
            return ['hours' => -1];
        }
        $hours = (int) floor(($reading->at - $reading->lastBackupAt) / 3600);

        return $hours >= self::BACKUP_MAX_AGE_HOURS ? ['hours' => $hours] : null;
    }

    /** @return array<string, int|string>|null */
    private static function missingReplica(ResourceReading $reading): ?array
    {
        return $reading->backupsHere && !$reading->replicaConfigured ? ['location' => 'same_machine'] : null;
    }

    /** @return array<string, int|string>|null */
    private static function lowDisk(ResourceReading $reading): ?array
    {
        if (null === $reading->diskTotalBytes || null === $reading->diskFreeBytes) {
            return null;
        }
        $ratio = $reading->diskFreeBytes / $reading->diskTotalBytes;

        return $ratio < self::MIN_FREE_DISK_RATIO ? ['free_percent' => (int) floor(100 * $ratio)] : null;
    }

    /** @return array<string, int|string>|null */
    private static function databaseNearLimit(ResourceReading $reading): ?array
    {
        $ratio = $reading->databaseBytes / ResourceReading::DATABASE_LIMIT_BYTES;

        return $ratio >= self::MAX_DATABASE_RATIO ? ['used_percent' => (int) floor(100 * $ratio)] : null;
    }

    /** @return array<string, int|string>|null */
    private function stuckEmail(): ?array
    {
        $count = $this->state->stuckEmails(Reloj::ahora()->modify(self::EMAIL_MAX_WAIT));

        return $count > 0 ? ['emails' => $count] : null;
    }

    /**
     * Nobody approves their own request: with fewer than two people able to approve (IT administrators or the additional function),
     * disposals, adjustments and reclassifications wait for ever.
     *
     * @return array<string, int|string>|null
     */
    private function tooFewApprovers(): ?array
    {
        $count = $this->state->approversAbleToSignIn(Reloj::ahora());

        return $count < self::MIN_IT_ADMINISTRATORS ? ['administrators' => $count] : null;
    }

    /** @return array<string, int|string>|null two administrators of different sites do not approve for each other */
    private function sitesWithoutSecondApprover(): ?array
    {
        if (null !== $this->tooFewApprovers()) {
            return null; // Same cause, already reported.
        }
        $sites = $this->state->sitesWithoutSecondApprover(Reloj::ahora());

        return [] === $sites ? null : ['sites' => \count($sites), 'names' => implode(', ', \array_slice($sites, 0, 5))];
    }

    /** @return array<string, int|string>|null */
    private function brokenSeals(): ?array
    {
        $count = $this->state->brokenAuditSeals();

        return $count > 0 ? ['seals' => $count] : null;
    }

    /** @return array<string, int|string>|null */
    private function testAccounts(): ?array
    {
        $count = $this->state->activeTestAccounts();

        return $count > 0 ? ['accounts' => $count] : null;
    }

    /** @return array<string, int|string>|null */
    private function stuckCount(): ?array
    {
        $count = $this->state->countsBeingClosed();

        return $count > 0 ? ['counts' => $count] : null;
    }
}

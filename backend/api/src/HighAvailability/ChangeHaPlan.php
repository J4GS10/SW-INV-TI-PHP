<?php

declare(strict_types=1);

namespace App\HighAvailability;

/**
 * Leaves the administrator's choice for the agent. Refuses it when the agent is not answering (nothing
 * would happen and the screen would wait forever) or when the server lacks the memory for that many copies.
 */
final readonly class ChangeHaPlan
{
    private const int GIB = 1_073_741_824;
    /** Oracle XE (3 GB), MinIO, Redis, Caddy, worker and backups, plus some room for the system. */
    private const float RESERVED_GIB = 4.25;
    /** One API copy (1.5 GB limit) and one frontend copy (256 MB). */
    private const float PER_COPY_GIB = 1.75;

    public function __construct(private HaStateStore $store)
    {
    }

    public function execute(int $copies, int $now): HaPlan
    {
        $report = $this->store->readReport();
        if (null === $report || !$report->alive($now)) {
            throw new HaAgentUnavailable();
        }
        if ($copies > self::maxCopiesFor($report->memoryBytes)) {
            throw new HaNotEnoughResources(self::maxCopiesFor($report->memoryBytes));
        }
        $plan = HaPlan::request($copies);
        $this->store->writeDesired($plan);

        return $plan;
    }

    /** How many copies fit in this server's memory (unknown memory: no limit beyond the maximum). */
    public static function maxCopiesFor(int $memoryBytes): int
    {
        if ($memoryBytes <= 0) {
            return HaPlan::MAX_COPIES;
        }
        $fit = (int) floor(($memoryBytes / self::GIB - self::RESERVED_GIB) / self::PER_COPY_GIB);

        return max(HaPlan::MIN_COPIES, min(HaPlan::MAX_COPIES, $fit));
    }
}

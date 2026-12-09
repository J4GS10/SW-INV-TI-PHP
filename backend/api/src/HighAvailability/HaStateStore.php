<?php

declare(strict_types=1);

namespace App\HighAvailability;

/** Where the plan is left for the agent and where its answers are read (the ha_estado volume). */
interface HaStateStore
{
    public function writeDesired(HaPlan $plan): void;

    public function readDesired(): ?HaPlan;

    /** @return array{requestId: string, ok: bool, copies: int, at: int, message: string}|null */
    public function readApplied(): ?array;

    public function readReport(): ?HaAgentReport;
}

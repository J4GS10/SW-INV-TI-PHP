<?php

declare(strict_types=1);

namespace App\Tareas;

use App\Operations\OperationalAlerts;
use App\Operations\Ports\ResourceReadingStore;
use App\Operations\SystemResources;

/** Checks every five minutes that backups, disk, mail and count closings are healthy, and warns if not; leaves the reading for the status screen. */
final readonly class RevisionOperativa implements TareaExclusiva
{
    public function __construct(private OperationalAlerts $alerts, private SystemResources $resources, private ResourceReadingStore $readings)
    {
    }

    public function nombre(): string
    {
        return 'operational_alerts';
    }

    public function cadaSegundos(): int
    {
        return 300;
    }

    /** @return array<string, int>|null */
    public function ejecutar(): ?array
    {
        $result = $this->alerts->evaluate();
        // Last: if the reading cannot be saved, the alerts have already been raised.
        $this->readings->save($this->resources->read());

        return 0 === $result['open'] && 0 === $result['resolved'] ? null : $result;
    }
}

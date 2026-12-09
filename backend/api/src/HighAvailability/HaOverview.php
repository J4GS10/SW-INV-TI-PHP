<?php

declare(strict_types=1);

namespace App\HighAvailability;

/** Everything the high-availability screen shows, from the plan and the agent's last report. */
final readonly class HaOverview
{
    /** Services shown on screen, in this order; `scaled` ones follow the number of copies. */
    private const array SERVICES = [
        'api_php' => true, 'frontend' => true, 'mercure' => false, 'worker_php' => false,
        'caddy' => false, 'oracle' => false, 'redis' => false, 'minio' => false,
    ];

    public function __construct(private HaStateStore $store)
    {
    }

    /** @return array<string, mixed> */
    public function build(int $now): array
    {
        $report = $this->store->readReport();
        $desired = $this->store->readDesired();
        $applied = $this->store->readApplied();
        $copies = $desired->copies ?? 1;
        $pending = null !== $desired && (null === $applied || $applied['requestId'] !== $desired->requestId);

        $services = [];
        foreach (self::SERVICES as $service => $scaled) {
            $containers = $report?->containersOf($service) ?? [];
            $services[] = [
                'service' => $service,
                'scaled' => $scaled,
                'expected' => $scaled ? $copies : 1,
                'healthy' => \count(array_filter($containers, [HaAgentReport::class, 'healthy'])),
                'containers' => array_map(static fn (array $c): array => [
                    'name' => $c['name'], 'state' => $c['state'], 'detail' => $c['detail'], 'healthy' => HaAgentReport::healthy($c),
                ], $containers),
            ];
        }

        return [
            'agent' => ['alive' => null !== $report && $report->alive($now), 'last_seen' => $report?->heartbeat],
            'host' => [
                'cpus' => $report?->cpus,
                'memory_bytes' => $report?->memoryBytes,
                'max_copies' => ChangeHaPlan::maxCopiesFor($report->memoryBytes ?? 0),
                'engine' => null === $report || '' === $report->engine ? null : $report->engine,
                // null while the agent has not said which engine runs the system.
                'client_ip_visible' => null === $report || '' === $report->engine ? null : !$report->hidesClientIp(),
            ],
            'copies' => $copies,
            'limits' => ['min' => HaPlan::MIN_COPIES, 'max' => HaPlan::MAX_COPIES],
            'pending' => $pending,
            'applied' => null === $applied ? null : [
                'ok' => $applied['ok'], 'copies' => $applied['copies'], 'at' => $applied['at'],
                // The agent's last compose output only matters when it failed.
                'message' => $applied['ok'] ? null : $applied['message'],
                'current' => null !== $desired && $applied['requestId'] === $desired->requestId,
            ],
            'services' => $services,
        ];
    }
}

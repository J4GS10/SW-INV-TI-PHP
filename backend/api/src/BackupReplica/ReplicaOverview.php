<?php

declare(strict_types=1);

namespace App\BackupReplica;

/** Everything the screen shows about the second copy of the backups; no secret is in it. */
final readonly class ReplicaOverview
{
    public const string MISSING = 'missing';
    public const string STARTING = 'starting';
    public const string OK = 'ok';
    public const string FAILING = 'failing';
    public const string UNKNOWN = 'unknown';

    public function __construct(private ReplicaStore $store)
    {
    }

    /** @return array<string, mixed> */
    public function build(int $now): array
    {
        $report = $this->store->report();
        $alive = null !== $report && $report->alive($now);
        $targets = $alive ? $report->targets : [];
        $current = $this->store->current();
        $pending = $this->store->pending();
        $result = $this->store->lastResult();

        return [
            'alive' => $alive,
            'state' => $this->state($alive, $targets, null !== $current),
            'folder' => $targets['folder'] ?? null,
            'remote' => $targets['remote'] ?? null,
            'network' => null === $current ? null : [
                'destination' => $current->visible(),
                'fingerprints' => $this->store->fingerprints(),
                'copy' => $targets['network'] ?? null,
            ],
            // The one being tried, or why the last one was refused; a success is already in `network`.
            'request' => null !== $pending
                ? ['pending' => true, 'destination' => $pending['destination']->visible(), 'error' => null]
                : (null === $result || $result['ok'] ? null : ['pending' => false, 'destination' => null, 'error' => $result['error']]),
        ];
    }

    /** @param array<string, array{state: string, last_ok: ?int, error: ?string}> $targets */
    private function state(bool $alive, array $targets, bool $saved): string
    {
        $states = array_column($targets, 'state');

        return match (true) {
            !$alive => self::UNKNOWN,
            \in_array('failing', $states, true) => self::FAILING,
            \in_array('copying', $states, true), $saved && !isset($targets['network']) => self::STARTING,
            [] === $states => self::MISSING,
            default => self::OK,
        };
    }
}

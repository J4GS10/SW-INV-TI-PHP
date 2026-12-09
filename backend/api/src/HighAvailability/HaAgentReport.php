<?php

declare(strict_types=1);

namespace App\HighAvailability;

/**
 * What the ha_agente last wrote: when (heartbeat), the server's resources and every container of
 * the system with its state, as Docker reports it.
 */
final readonly class HaAgentReport
{
    /** The agent writes every 5 seconds; after this long without news it is considered stopped. */
    public const int STALE_AFTER_SECONDS = 45;

    /** @param list<array{service: string, name: string, state: string, detail: string}> $containers */
    public function __construct(
        public int $heartbeat,
        public int $cpus,
        public int $memoryBytes,
        public array $containers,
        public string $engine = '',
    ) {
    }

    /**
     * Docker Desktop (Windows and macOS) publishes ports through its own proxy: every connection arrives
     * from Docker's gateway and the client's address is lost. Docker Engine on Linux keeps it.
     */
    public function hidesClientIp(): bool
    {
        return str_contains(strtolower($this->engine), 'docker desktop');
    }

    /** Parses the agent's tab-separated file; null when it is not there or makes no sense. */
    public static function parse(string $text): ?self
    {
        $heartbeat = 0;
        $cpus = 0;
        $memory = 0;
        $engine = '';
        $containers = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $f = explode("\t", trim($line, "\r\n"));
            if ('latido' === $f[0] && isset($f[1])) {
                $heartbeat = (int) $f[1];
            } elseif ('equipo' === $f[0] && isset($f[2])) {
                [$cpus, $memory, $engine] = [(int) $f[1], (int) $f[2], trim($f[3] ?? '')];
            } elseif (4 === \count($f) && '' !== $f[0]) {
                $containers[] = ['service' => $f[0], 'name' => $f[1], 'state' => $f[2], 'detail' => $f[3]];
            }
        }

        return $heartbeat > 0 ? new self($heartbeat, $cpus, $memory, $containers, $engine) : null;
    }

    public function alive(int $now): bool
    {
        return $now - $this->heartbeat <= self::STALE_AFTER_SECONDS;
    }

    /** @return list<array{service: string, name: string, state: string, detail: string}> */
    public function containersOf(string $service): array
    {
        return array_values(array_filter($this->containers, static fn (array $c): bool => $c['service'] === $service));
    }

    /**
     * Running and, when the container has a health check, healthy.
     *
     * @param array{service?: string, name?: string, state: string, detail: string} $container
     */
    public static function healthy(array $container): bool
    {
        return 'running' === $container['state'] && !str_contains($container['detail'], '(unhealthy)')
            && !str_contains($container['detail'], '(health: starting)');
    }
}

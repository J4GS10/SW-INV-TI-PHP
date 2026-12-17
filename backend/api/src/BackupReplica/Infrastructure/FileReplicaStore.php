<?php

declare(strict_types=1);

namespace App\BackupReplica\Infrastructure;

use App\BackupReplica\Domain\NetworkDestination;
use App\BackupReplica\Domain\ReplicaReport;
use App\BackupReplica\ReplicaStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The files are described in deploy/backup/replicar.sh, which reads and writes them on the other side. */
final readonly class FileReplicaStore implements ReplicaStore
{
    private const string PENDING = 'pendiente';
    private const string CURRENT = 'destino';
    private string $dir;

    public function __construct(
        #[Autowire(env: 'default::REPLICA_STATE_DIR')] ?string $dir,
        #[Autowire('%kernel.project_dir%/var/replica')] string $defaultDir,
    ) {
        $this->dir = rtrim($dir ?? $defaultDir, '/');
    }

    public function request(NetworkDestination $destination, string $requestId): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0o755, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("Replica state directory not available: {$this->dir}");
        }
        $text = '';
        foreach (['pedido' => $requestId, ...$destination->withSecret()] as $field => $value) {
            $text .= $field.'='.base64_encode($value)."\n";
        }
        $tmp = "{$this->dir}/.".self::PENDING.'.'.bin2hex(random_bytes(4));
        // Only its owner reads it from the first byte: it carries a password.
        $previous = umask(0o077);
        try {
            $written = false !== @file_put_contents($tmp, $text) && @rename($tmp, "{$this->dir}/".self::PENDING);
        } finally {
            umask($previous);
        }
        if (!$written) {
            @unlink($tmp);
            throw new \RuntimeException("Backup destination could not be written in {$this->dir}");
        }
    }

    public function remove(): void
    {
        foreach ([self::PENDING, self::CURRENT, 'known_hosts', 'huella', 'resultado'] as $name) {
            $path = "{$this->dir}/{$name}";
            if (is_file($path) && !@unlink($path) && is_file($path)) {
                throw new \RuntimeException("Backup destination could not be removed from {$this->dir}");
            }
        }
    }

    public function current(): ?NetworkDestination
    {
        return $this->destination(self::CURRENT)['destination'] ?? null;
    }

    public function pending(): ?array
    {
        return $this->destination(self::PENDING);
    }

    public function lastResult(): ?array
    {
        if (1 !== preg_match('/^pedido=([0-9a-f-]{36}) resultado=(OK|ERROR) error=(\S+) fecha=(\d+)$/', trim($this->read('resultado') ?? ''), $m)) {
            return null;
        }

        return ['id' => $m[1], 'ok' => 'OK' === $m[2], 'error' => '-' === $m[3] ? null : $m[3], 'at' => (int) $m[4]];
    }

    public function report(): ?ReplicaReport
    {
        $text = $this->read('estado');

        return null === $text ? null : ReplicaReport::parse($text);
    }

    public function fingerprints(): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $this->read('huella') ?? ''))));
    }

    /** @return array{id: string, destination: NetworkDestination}|null */
    private function destination(string $name): ?array
    {
        $fields = [];
        foreach (explode("\n", $this->read($name) ?? '') as $line) {
            [$field, $value] = [...explode('=', $line, 2), ''];
            $fields[$field] = (string) base64_decode($value, true);
        }
        if (isset($fields['port'])) {
            $fields['port'] = (int) $fields['port'];
        }
        $type = (string) ($fields['type'] ?? '');
        if (!\in_array($type, NetworkDestination::TYPES, true) || [] !== NetworkDestination::problems($type, $fields)) {
            return null;
        }

        return ['id' => (string) ($fields['pedido'] ?? ''), 'destination' => NetworkDestination::from($type, $fields)];
    }

    private function read(string $name): ?string
    {
        $path = "{$this->dir}/{$name}";
        $text = is_file($path) ? @file_get_contents($path, length: 16384) : false;

        return false === $text ? null : $text;
    }
}

<?php

declare(strict_types=1);

namespace App\BackupReplica\Domain;

/** What the replica service last said of itself and of each place it copies to (deploy/backup/replicar.sh). */
final readonly class ReplicaReport
{
    /** It writes every two seconds: past this it is stopped. */
    private const int ALIVE_SECONDS = 60;
    private const array KINDS = ['carpeta' => 'folder', 'remoto' => 'remote', 'pantalla' => 'network'];
    private const array STATES = ['copiando' => 'copying', 'ok' => 'ok', 'falla' => 'failing'];

    /** @param array<string, array{state: string, last_ok: ?int, error: ?string}> $targets by kind */
    private function __construct(public int $heartbeat, public array $targets)
    {
    }

    public static function parse(string $text): ?self
    {
        $heartbeat = null;
        $targets = [];
        foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
            $columns = explode("\t", $line);
            if ('latido' === $columns[0]) {
                $heartbeat = (int) ($columns[1] ?? 0);
            } elseif (4 === \count($columns) && isset(self::KINDS[$columns[0]], self::STATES[$columns[1]])) {
                $targets[self::KINDS[$columns[0]]] = [
                    'state' => self::STATES[$columns[1]],
                    'last_ok' => (int) $columns[2] > 0 ? (int) $columns[2] : null,
                    'error' => 1 === preg_match('/^[A-Z_]{2,40}$/', $columns[3]) ? $columns[3] : null,
                ];
            }
        }

        return null === $heartbeat ? null : new self($heartbeat, $targets);
    }

    public function alive(int $now): bool
    {
        return $now - $this->heartbeat <= self::ALIVE_SECONDS;
    }

    public function failing(): bool
    {
        return \in_array('failing', array_column($this->targets, 'state'), true);
    }
}

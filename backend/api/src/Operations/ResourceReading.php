<?php

declare(strict_types=1);

namespace App\Operations;

/** What was measured at one moment: backups, their disk and the space the data takes. Null: it cannot be known here. */
final readonly class ResourceReading
{
    /** Oracle XE stops accepting data at 12 GB. */
    public const int DATABASE_LIMIT_BYTES = 12 * 1_073_741_824;

    public function __construct(
        public int $at,
        /** Whether this installation makes its own backups; without them the rest of the backup data means nothing. */
        public bool $backupsHere,
        public ?int $lastBackupAt,
        public ?int $lastBackupBytes,
        public int $backups,
        public bool $replicaConfigured,
        public ?int $diskTotalBytes,
        public ?int $diskFreeBytes,
        public int $databaseBytes,
        /** The second copy is configured but is not being made. */
        public bool $replicaFailing = false,
    ) {
    }

    /** @return array<string, int|bool|null> */
    public function toArray(): array
    {
        return [
            'at' => $this->at,
            'backups_here' => $this->backupsHere,
            'last_backup_at' => $this->lastBackupAt,
            'last_backup_bytes' => $this->lastBackupBytes,
            'backups' => $this->backups,
            'replica_configured' => $this->replicaConfigured,
            'replica_failing' => $this->replicaFailing,
            'disk_total_bytes' => $this->diskTotalBytes,
            'disk_free_bytes' => $this->diskFreeBytes,
            'database_bytes' => $this->databaseBytes,
            'database_limit_bytes' => self::DATABASE_LIMIT_BYTES,
        ];
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): ?self
    {
        $number = static fn (string $key): ?int => \is_int($data[$key] ?? null) ? $data[$key] : null;
        $at = $number('at');

        return null === $at ? null : new self($at, true === ($data['backups_here'] ?? null), $number('last_backup_at'), $number('last_backup_bytes'),
            $number('backups') ?? 0, true === ($data['replica_configured'] ?? null), $number('disk_total_bytes'), $number('disk_free_bytes'),
            $number('database_bytes') ?? 0, true === ($data['replica_failing'] ?? null));
    }
}

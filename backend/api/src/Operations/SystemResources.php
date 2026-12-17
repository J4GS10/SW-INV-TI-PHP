<?php

declare(strict_types=1);

namespace App\Operations;

use App\BackupReplica\ReplicaStore;
use App\Operations\Ports\SystemState;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Measures backups, disk and database. It runs in the worker, the only process that sees the backup folder (read-only):
 * the API, which faces the network, never has it and shows the last reading the worker left.
 */
final readonly class SystemResources
{
    public function __construct(
        private SystemState $state,
        private ReplicaStore $replica,
        #[Autowire('%env(default::BACKUP_ALERT_DIR)%')] private ?string $backupDir = null,
        #[Autowire('%env(default::BACKUP_REPLICA_CONFIGURED)%')] private ?string $replicaConfigured = null,
    ) {
    }

    public function read(): ResourceReading
    {
        $dir = (string) $this->backupDir;
        $newest = null;
        $size = null;
        $files = '' === $dir ? [] : (glob($dir.'/inventario_*.dmp') ?: []);
        foreach ($files as $file) {
            $time = (int) @filemtime($file);
            if ($time > 0 && (null === $newest || $time > $newest)) {
                [$newest, $size] = [$time, (int) @filesize($file)];
            }
        }
        $total = '' !== $dir && is_dir($dir) ? @disk_total_space($dir) : false;
        $free = '' !== $dir && is_dir($dir) ? @disk_free_space($dir) : false;
        $known = false !== $total && false !== $free && $total > 0.0;

        $now = time();
        $configured = '' !== (string) $this->replicaConfigured || null !== $this->replica->current();
        $report = $this->replica->report();
        // Stopped is as bad as failing: nobody is making the copy.
        $failing = $configured && null !== $report && ($report->failing() || !$report->alive($now));

        return new ResourceReading($now, '' !== $dir, $newest, $size, \count($files), $configured,
            $known ? (int) $total : null, $known ? (int) $free : null, $this->state->databaseBytes(), $failing);
    }
}

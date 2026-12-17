<?php

declare(strict_types=1);

namespace App\BackupReplica;

use App\BackupReplica\Domain\NetworkDestination;
use App\BackupReplica\Domain\ReplicaReport;

/**
 * The exchange with the replica service (the replica_estado volume): the request is left there and its answers are read.
 * The API never connects to the destination. It is kept out of the database on purpose: a copy of the database restored
 * on another server must not start writing over the backups of the original.
 */
interface ReplicaStore
{
    /** Leaves a destination to be tried; it replaces the one in use only if it passes. */
    public function request(NetworkDestination $destination, string $requestId): void;

    /** Forgets the destination in use and any being tried, with their credentials. */
    public function remove(): void;

    public function current(): ?NetworkDestination;

    /** @return array{id: string, destination: NetworkDestination}|null */
    public function pending(): ?array;

    /** @return array{id: string, ok: bool, error: ?string, at: int}|null */
    public function lastResult(): ?array;

    public function report(): ?ReplicaReport;

    /** @return list<string> fingerprints of the SFTP server, fixed when it was accepted */
    public function fingerprints(): array;
}

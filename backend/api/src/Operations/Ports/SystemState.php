<?php

declare(strict_types=1);

namespace App\Operations\Ports;

/** What the health checks need to know about the data; the data layer answers (App\Repositorio\OperationsOracle). */
interface SystemState
{
    /** E-mails that failed for good, or that have been waiting to be sent since before `$waitingSince`. */
    public function stuckEmails(\DateTimeImmutable $waitingSince): int;

    /** IT administrators able to sign in at `$now`: active and not locked by the system administrator. */
    public function approversAbleToSignIn(\DateTimeImmutable $now): int;

    /** @return list<string> sites where fewer than two people able to sign in may approve: a request made there by one of them waits for ever */
    public function sitesWithoutSecondApprover(\DateTimeImmutable $now): array;

    /** Sealed blocks of the audit that no longer match their seal. */
    public function brokenAuditSeals(): int;

    /** Test accounts, which share one password, still able to sign in. */
    public function activeTestAccounts(): int;

    /** Space taken by the system's own tables, indexes and attachments kept in the database. */
    public function databaseBytes(): int;

    /** Inventory counts whose closing has started and not finished. */
    public function countsBeingClosed(): int;
}

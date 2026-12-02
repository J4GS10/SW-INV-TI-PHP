<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * Something watched that is below its threshold right now. `subject` identifies it among the alerts
 * of its kind ("CON:12", "WAR:3:2027-01"); `params` describe it so every screen shows it in its own
 * language; `email` is the context of its email template; `dueOn` (Y-m-d) is when it happens, for
 * the kinds where each person chooses how long before to be warned.
 */
final readonly class Condition
{
    /**
     * @param array<string, scalar|null>  $params
     * @param array<string, mixed>        $email
     */
    public function __construct(
        public AlertKind $kind,
        public string $subject,
        public ?int $site,
        public array $params,
        public array $email = [],
        public ?string $dueOn = null,
    ) {
    }

    public function key(): string
    {
        return $this->kind->value.'|'.$this->subject;
    }
}

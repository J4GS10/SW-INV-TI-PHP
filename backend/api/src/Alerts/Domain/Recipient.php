<?php

declare(strict_types=1);

namespace App\Alerts\Domain;

/**
 * A user who may receive alerts, with what they asked for. `sites` null means global scope.
 */
final readonly class Recipient
{
    /**
     * @param list<int>|null                                                               $sites
     * @param array<string, array{enabled: bool, email: bool, in_app: bool, lead: ?int}> $preferences by AlertKind value
     */
    public function __construct(
        public string $userId,
        public string $role,
        public ?string $email,
        public ?array $sites,
        public array $preferences = [],
    ) {
    }

    /**
     * What this person gets for a kind: their own choice if they made one, otherwise the default of
     * their role. A role that cannot see the data never gets it, whatever the stored preference says.
     *
     * @return array{enabled: bool, email: bool, in_app: bool, lead: ?int}
     */
    public function wants(AlertKind $kind): array
    {
        if (!$kind->allows($this->role)) {
            return ['enabled' => false, 'email' => false, 'in_app' => false, 'lead' => null];
        }
        $own = $this->preferences[$kind->value] ?? null;
        if (null !== $own) {
            return [...$own, 'lead' => $own['lead'] ?? $kind->defaultLead()];
        }
        $default = $kind->isDefaultFor($this->role);

        return ['enabled' => $default, 'email' => $default, 'in_app' => $default, 'lead' => $kind->defaultLead()];
    }

    /** A site-less alert (licences, models) is for everyone who may see the kind. */
    public function sees(?int $site): bool
    {
        return null === $site || null === $this->sites || \in_array($site, $this->sites, true);
    }

    /**
     * Whether this alert goes to this person now: wanted, in scope and, for kinds with a lead time,
     * already inside their own lead (a person may want the depreciation warning 6 months before).
     */
    public function shouldReceive(AlertKind $kind, ?int $site, ?\DateTimeImmutable $dueOn, \DateTimeImmutable $today): bool
    {
        $wants = $this->wants($kind);
        if (!$wants['enabled'] || (!$wants['email'] && !$wants['in_app']) || !$this->sees($site)) {
            return false;
        }
        if (null !== $dueOn && null !== $wants['lead']) {
            return $dueOn <= $today->modify("+{$wants['lead']} months");
        }

        return true;
    }
}

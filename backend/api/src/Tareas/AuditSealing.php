<?php

declare(strict_types=1);

namespace App\Tareas;

use App\Security\AuditSeal;

/** Every hour seals the new audit events and checks again the blocks that have gone longest unchecked; a broken one raises AUDIT_SEAL_BROKEN. */
final readonly class AuditSealing implements TareaExclusiva
{
    public function __construct(private AuditSeal $seal)
    {
    }

    public function nombre(): string
    {
        return 'audit_seal';
    }

    public function cadaSegundos(): int
    {
        return 3600;
    }

    /** @return array<string, int>|null */
    public function ejecutar(): ?array
    {
        $sealed = $this->seal->seal();
        $broken = \count($this->seal->verify()['broken']);

        return 0 === $sealed && 0 === $broken ? null : ['sealed' => $sealed, 'broken' => $broken];
    }
}

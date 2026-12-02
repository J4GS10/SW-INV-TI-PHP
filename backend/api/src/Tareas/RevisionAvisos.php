<?php

declare(strict_types=1);

namespace App\Tareas;

use App\Alerts\Application\AlertEvaluator;
use App\Alerts\Application\WeeklyDigest;

/**
 * Cada 15 minutos revisa los umbrales (consumibles, tinta, licencias, garantías, préstamos, tickets,
 * depreciación, fin de soporte y edad de los equipos), avisa lo que acaba de cruzar su umbral y, los
 * lunes desde las 7:00, envía el resumen de lo que sigue abierto. Una sola réplica a la vez.
 */
final readonly class RevisionAvisos implements TareaExclusiva
{
    public function __construct(private AlertEvaluator $evaluator, private WeeklyDigest $digest)
    {
    }

    public function nombre(): string
    {
        return 'threshold_alerts';
    }

    public function cadaSegundos(): int
    {
        return 900;
    }

    /** @return array<string, mixed>|null */
    public function ejecutar(): ?array
    {
        $changes = $this->evaluator->evaluateAll();
        $digest = $this->digest->runIfDue();
        if ([] === $changes && null === $digest) {
            return null;
        }

        return ['changes' => $changes, 'digest' => $digest];
    }
}

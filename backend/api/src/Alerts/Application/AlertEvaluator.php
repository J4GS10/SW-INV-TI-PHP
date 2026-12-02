<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertKind;
use App\Alerts\Domain\AlertText;
use App\Alerts\Domain\Condition;
use App\Alerts\Domain\Recipient;
use App\Alerts\Domain\Thresholds;
use App\Alerts\Infrastructure\AlertStore;
use App\Config\Ajustes;
use App\Correo\Notificador;
use App\Db\Transaccion;
use App\Dominio\Reloj;
use App\Notificaciones\EventoNotificacion;
use App\Notificaciones\Infrastructure\ReglasNotificacion;
use App\Realtime\UpdatePublisher;
use App\Seguridad\Alcance;

/**
 * Opens an alert when something crosses its threshold, resolves it when it is fine again and warns
 * only on the crossing: an alert that stays open is not repeated (the weekly digest reminds it).
 * Each alert goes to the people who asked for it (their own preference or the default of their
 * role), within their sites, by the channels they chose, and only if the rule of its event is on.
 *
 * The first evaluation ever only records what is already low (baseline): nobody gets a flood of
 * alerts for things that were low before the feature existed; the first digest lists them.
 */
final readonly class AlertEvaluator
{
    public const string BASELINE = 'BASELINE';

    public function __construct(
        private AlertStore $store,
        private AlertConditions $conditions,
        private Transaccion $transaccion,
        private Notificador $notificador,
        private ReglasNotificacion $reglas,
        private UpdatePublisher $publisher,
        private Ajustes $ajustes,
        private Alcance $alcance,
    ) {
    }

    /** @return array<string, array{opened: int, resolved: int, delivered: int}> by kind, only the kinds that changed */
    public function evaluateAll(): array
    {
        $silent = $this->transaccion->ejecutar(fn (): bool => $this->store->claimPeriod(self::BASELINE));
        $summary = [];
        foreach (AlertKind::cases() as $kind) {
            $result = $this->evaluate($kind, null, $silent);
            if (array_sum($result) > 0) {
                $summary[$kind->value] = $result;
            }
        }

        return $summary;
    }

    /** Right after a stock movement: warns at once if this consumable just went below its minimum. */
    public function consumable(int $id): void
    {
        $this->evaluate(AlertKind::CONSUMABLE_LOW, $id);
    }

    /** Right after a cartridge reading, refill or removal. */
    public function cartridge(int $id): void
    {
        $this->evaluate(AlertKind::INK_LOW, $id);
    }

    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(Reloj::ahora()->setTimezone(new \DateTimeZone($this->ajustes->zonaHoraria))->format('Y-m-d'));
    }

    /** @return list<Recipient> */
    public function recipients(): array
    {
        return array_map(static fn (array $r): Recipient => new Recipient($r['user'], $r['role'], $r['email'], $r['sites'], $r['preferences']),
            $this->store->recipients());
    }

    /**
     * Runs in system mode, also when a user's stock movement triggers it: the alert belongs to the
     * system, it must read every recipient's preferences and email and write their deliveries, and
     * each recipient's own sites decide what reaches them (Recipient::sees). Nothing read here is
     * returned to the user who triggered it.
     *
     * @return array{opened: int, resolved: int, delivered: int}
     */
    private function evaluate(AlertKind $kind, ?int $only, bool $silent = false): array
    {
        return $this->alcance->elevado(fn (): array => $this->evaluateInSystemMode($kind, $only, $silent));
    }

    /** @return array{opened: int, resolved: int, delivered: int} */
    private function evaluateInSystemMode(AlertKind $kind, ?int $only, bool $silent): array
    {
        return $this->transaccion->ejecutar(function () use ($kind, $only, $silent): array {
            $today = $this->today();
            $recipients = $this->recipients();
            $lead = $kind->defaultLead() ?? 0;
            foreach ($recipients as $r) {
                $lead = max($lead, (int) ($r->wants($kind)['lead'] ?? 0));
            }
            $current = $this->conditions->current($kind, new Thresholds($this->store->thresholds()), $today, $only, $lead);
            $subject = null === $only ? null : (AlertKind::CONSUMABLE_LOW === $kind ? 'CON:' : 'INK:').$only;

            $open = [];
            foreach ($this->store->openStates($kind->value) as $s) {
                if (null === $subject || $s['subject'] === $subject) {
                    $open[$s['kind'].'|'.$s['subject']] = $s;
                }
            }
            $resolved = array_values(array_map(static fn (array $s): int => $s['id'], array_diff_key($open, $current)));
            $this->store->resolveStates($resolved);

            /** @var list<array{id: int, condition: Condition, new: bool}> $candidates */
            $candidates = [];
            foreach ($current as $key => $c) {
                $title = AlertText::title($kind, $c->params);
                $detail = json_encode($c->params, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
                if (isset($open[$key])) {
                    $this->store->refreshState($open[$key]['id'], $title, $detail);
                    // With a lead time, an open alert reaches each person once inside their own lead.
                    if (null !== $c->dueOn) {
                        $candidates[] = ['id' => $open[$key]['id'], 'condition' => $c, 'new' => false];
                    }
                    continue;
                }
                $candidates[] = ['id' => $this->store->openState($kind->value, $c->subject, $c->site, $title, $detail, $c->dueOn), 'condition' => $c, 'new' => true];
            }

            $delivered = $this->deliver($kind, $candidates, $recipients, $today, $silent);

            return ['opened' => \count(array_filter($candidates, static fn (array $x): bool => $x['new'])), 'resolved' => \count($resolved), 'delivered' => $delivered];
        });
    }

    /**
     * @param list<array{id: int, condition: Condition, new: bool}> $candidates
     * @param list<Recipient>                                      $recipients
     */
    private function deliver(AlertKind $kind, array $candidates, array $recipients, \DateTimeImmutable $today, bool $silent): int
    {
        if ([] === $candidates) {
            return 0;
        }
        $event = EventoNotificacion::from($kind->event());
        if (!$this->reglas->cargar($event)->activa) {
            return 0;
        }
        $already = $this->store->delivered(array_map(static fn (array $x): int => $x['id'], $candidates));
        $count = 0;
        foreach ($candidates as ['id' => $state, 'condition' => $c, 'new' => $new]) {
            $title = AlertText::title($kind, $c->params);
            $detail = json_encode($c->params, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
            $due = null === $c->dueOn ? null : new \DateTimeImmutable($c->dueOn);
            $emails = [];
            foreach ($recipients as $r) {
                if (isset($already[$r->userId.'|'.$state]) || !$r->shouldReceive($kind, $c->site, $due, $today)) {
                    continue;
                }
                $wants = $r->wants($kind);
                // Baseline: recorded as known, without bell or email.
                $inApp = !$silent && $wants['in_app'];
                $email = !$silent && $wants['email'] && null !== $r->email;
                $this->store->deliver($r->userId, $state, $kind->value, $title, $detail, $inApp, $email);
                ++$count;
                if ($inApp) {
                    $this->publisher->userNotified($r->userId);
                }
                if ($email) {
                    $emails[] = (string) $r->email;
                }
            }
            // A new alert also goes to the copies of its rule (administrators, AD groups, fixed addresses).
            if (!$silent && ($new || [] !== $emails)) {
                $context = [...$c->email, 'titulo' => $title, 'enlace' => $kind->link()];
                $this->transaccion->alConfirmar(fn () => $this->notificador->enviar($event->value, $context, $emails, copiarAdmins: $new));
            }
        }

        return $count;
    }
}

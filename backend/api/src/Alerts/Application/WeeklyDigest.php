<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertKind;
use App\Config\Ajustes;
use App\Correo\Notificador;
use App\Db\Transaccion;
use App\Dominio\Reloj;
use App\Alerts\Infrastructure\AlertStore;
use App\Realtime\UpdatePublisher;

/**
 * Every Monday from 07:00 (organisation time), once per ISO week even with several workers: each
 * person gets the list of the alerts that are still open, within their sites and among the kinds
 * they asked for, by their channels. Nobody gets an empty digest.
 */
final readonly class WeeklyDigest
{
    public const string KIND = 'digest';
    private const int HOUR = 7;

    public function __construct(
        private AlertStore $store,
        private AlertEvaluator $evaluator,
        private Transaccion $transaccion,
        private Notificador $notificador,
        private UpdatePublisher $publisher,
        private Ajustes $ajustes,
    ) {
    }

    public function due(\DateTimeImmutable $now): bool
    {
        $local = $now->setTimezone(new \DateTimeZone($this->ajustes->zonaHoraria));

        return '1' === $local->format('N') && (int) $local->format('G') >= self::HOUR;
    }

    /** @return array{period: string, sent: int}|null null when it is not time or the week was already sent */
    public function runIfDue(): ?array
    {
        $now = Reloj::ahora();
        if (!$this->due($now)) {
            return null;
        }
        $period = 'W'.$now->setTimezone(new \DateTimeZone($this->ajustes->zonaHoraria))->format('o-W');

        return $this->transaccion->ejecutar(function () use ($period): ?array {
            if (!$this->store->claimPeriod($period)) {
                return null;
            }

            return ['period' => $period, 'sent' => $this->send()];
        });
    }

    private function send(): int
    {
        $today = $this->evaluator->today();
        $open = $this->store->openStates();
        $sent = 0;
        foreach ($this->evaluator->recipients() as $r) {
            $titles = [];
            $kinds = [];
            $inApp = false;
            $email = false;
            foreach ($open as $s) {
                $kind = AlertKind::tryFrom($s['kind']);
                $due = null === $s['due_on'] ? null : new \DateTimeImmutable($s['due_on']);
                if (null === $kind || !$r->shouldReceive($kind, $s['site'], $due, $today)) {
                    continue;
                }
                $wants = $r->wants($kind);
                $inApp = $inApp || $wants['in_app'];
                $email = $email || $wants['email'];
                $titles[] = $s['title'];
                $kinds[$kind->value] = ($kinds[$kind->value] ?? 0) + 1;
            }
            if ([] === $titles) {
                continue;
            }
            $email = $email && null !== $r->email;
            $total = \count($titles);
            $this->store->deliver($r->userId, null, self::KIND, "Resumen semanal: {$total} avisos siguen abiertos",
                json_encode(['count' => $total, 'kinds' => $kinds], \JSON_THROW_ON_ERROR), $inApp, $email);
            ++$sent;
            if ($inApp) {
                $this->publisher->userNotified($r->userId);
            }
            if ($email) {
                $to = (string) $r->email;
                $this->transaccion->alConfirmar(fn () => $this->notificador->enviar('resumen_avisos', ['total' => $total, 'items' => $titles], [$to], copiarAdmins: false));
            }
        }

        return $sent;
    }
}

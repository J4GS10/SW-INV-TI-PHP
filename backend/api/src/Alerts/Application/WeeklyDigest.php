<?php

declare(strict_types=1);

namespace App\Alerts\Application;

use App\Alerts\Domain\AlertKind;
use App\Alerts\Domain\Recipient;
use App\Config\Ajustes;
use App\Correo\Notificador;
use App\DataQuality\Application\DataQuality;
use App\Db\Transaccion;
use App\Dominio\Reloj;
use App\Alerts\Infrastructure\AlertStore;
use App\Realtime\UpdatePublisher;

/**
 * Every Monday from 07:00 (organisation time), once per ISO week even with several workers: each
 * person gets the list of the alerts that are still open, within their sites and among the kinds
 * they asked for, by their channels. Whoever can put data in order (App\DataQuality) also gets how much is left,
 * unless they turned off every alert of a channel. Nobody gets an empty digest.
 */
final readonly class WeeklyDigest
{
    public const string KIND = 'digest';
    /** The bell entry that opens the data quality screen. */
    public const string QUALITY = 'data_quality';
    private const int HOUR = 7;

    /** The e-mails are in Spanish: the screen shows these same points in the language of each person. */
    private const array QUALITY_LABELS = [
        'duplicates' => 'Registros que parecen repetidos',
        'custody_inactive_person' => 'Equipos en manos de personas inactivas',
        'status_mismatch' => 'Equipos cuyo estado no coincide con la custodia',
        'assets_without_serial' => 'Equipos sin serie del fabricante',
        'missing_specifications' => 'Equipos sin características obligatorias',
        'ip_out_of_range' => 'Direcciones IP fuera de los rangos de su sede',
        'extensions_without_device' => 'Extensiones sin aparato',
        'people_unclassified' => 'Personas sin departamento definido',
        'provisional_emails' => 'Personas con correo provisional',
    ];

    public function __construct(
        private AlertStore $store,
        private AlertEvaluator $evaluator,
        private Transaccion $transaccion,
        private Notificador $notificador,
        private UpdatePublisher $publisher,
        private Ajustes $ajustes,
        private DataQuality $quality,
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

    /** Sends it now, whatever the day. Returns how many people got one. */
    public function send(): int
    {
        $today = $this->evaluator->today();
        $open = $this->store->openStates();
        $left = $this->quality->counter();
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
            $quality = $left($r->role, $r->sites);
            $records = array_sum($quality);
            if ([] === $titles && 0 === $records) {
                continue;
            }
            if ($records > 0) {
                [$bell, $mail] = self::channels($r);
                $inApp = $inApp || $bell;
                $email = $email || $mail;
            }
            if (!$inApp && !$email) {
                continue;
            }
            $email = $email && null !== $r->email;
            $total = \count($titles);
            if ($total > 0) {
                $this->store->deliver($r->userId, null, self::KIND, "Resumen semanal: {$total} avisos siguen abiertos",
                    json_encode(['count' => $total, 'kinds' => $kinds], \JSON_THROW_ON_ERROR), $inApp, $email);
            }
            if ($records > 0) {
                $this->store->deliver($r->userId, null, self::QUALITY, "Calidad de datos: {$records} por revisar",
                    json_encode(['count' => $records, 'checks' => $quality], \JSON_THROW_ON_ERROR), $inApp, $email);
            }
            ++$sent;
            if ($inApp) {
                $this->publisher->userNotified($r->userId);
            }
            if ($email) {
                $to = (string) $r->email;
                $context = ['total' => $total, 'items' => $titles, 'registros' => $records,
                    'resumen' => implode(' y ', array_filter([$total > 0 ? "{$total} avisos abiertos" : '', $records > 0 ? "{$records} datos por ordenar" : ''])),
                    'calidad' => array_map(static fn (string $key, int $n): array => ['nombre' => self::QUALITY_LABELS[$key] ?? $key, 'total' => $n], array_keys($quality), $quality)];
                $this->transaccion->alConfirmar(fn () => $this->notificador->enviar('resumen_avisos', $context, [$to], copiarAdmins: false));
            }
        }

        return $sent;
    }

    /** @return array{0: bool, 1: bool} bell and e-mail: the ones this person uses for at least one kind of alert */
    private static function channels(Recipient $r): array
    {
        $wanted = array_filter(array_map($r->wants(...), AlertKind::cases()), static fn (array $w): bool => $w['enabled']);

        return [array_any($wanted, static fn (array $w): bool => $w['in_app']), array_any($wanted, static fn (array $w): bool => $w['email'])];
    }
}

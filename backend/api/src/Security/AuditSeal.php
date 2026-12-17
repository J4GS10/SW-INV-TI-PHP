<?php

declare(strict_types=1);

namespace App\Security;

use App\Config\Ajustes;
use App\Db\Transaccion;
use App\Dominio\Reloj;
use App\Security\Infrastructure\AuditSealStore;
use Psr\Log\LoggerInterface;

/**
 * Chained seal of the audit. The application can only add events, but whoever controls the database could change them:
 * each block summarises the events of an interval together with the previous block, and is signed with a key that is not
 * in the database (HMAC_KEYS), so a changed, added or removed event no longer matches and cannot be signed again.
 *
 * Blocks are sealed an hour late, once no open transaction can still add an event to them, and in the background: a seal
 * per event would make every request wait for the previous one. The number and hash of each new seal also go to the log,
 * which is kept outside the database: that is what reveals a removal of the latest blocks.
 *
 * @phpstan-import-type Seal from AuditSealStore
 */
final readonly class AuditSeal
{
    private const string START = '0000000000000000000000000000000000000000000000000000000000000000';
    private const string MOMENT = 'Y-m-d H:i:s.u';
    private const string SETTLED = '-1 hour';
    private const int MAX_BLOCKS = 60;

    public function __construct(private AuditSealStore $store, private Transaccion $transaction, private Ajustes $settings, private LoggerInterface $logger)
    {
    }

    /** Seals what is pending, up to an hour ago, in blocks of a day at most. @return int blocks sealed */
    public function seal(?\DateTimeImmutable $now = null): int
    {
        $limit = ($now ?? Reloj::ahora())->setTimezone(new \DateTimeZone('UTC'))->modify(self::SETTLED);
        $sealed = 0;
        while ($sealed < self::MAX_BLOCKS && $this->transaction->ejecutar(fn (): bool => $this->sealNext($limit))) {
            ++$sealed;
        }

        return $sealed;
    }

    /**
     * Checks the blocks that have gone longest without it.
     *
     * @return array{checked: int, broken: list<int>}
     */
    public function verify(?int $limit = 100): array
    {
        $broken = [];
        $seals = $this->store->leastRecentlyVerified($limit);
        foreach ($seals as $seal) {
            $intact = $this->intact($seal);
            $this->store->verified($seal['number'], $intact);
            if (!$intact) {
                $broken[] = $seal['number'];
                $this->logger->critical('audit.seal_broken', ['seal' => $seal['number'], 'from' => $seal['from'], 'to' => $seal['to']]);
            }
        }

        return ['checked' => \count($seals), 'broken' => $broken];
    }

    /** After changing HMAC_KEYS: signs with the new key only what the previous ones recognise. */
    public function signAgain(): void
    {
        $this->transaction->ejecutar(function (): void {
            $this->store->lock();
            foreach ($this->store->leastRecentlyVerified(null) as $seal) {
                if ($this->signed($seal)) {
                    $this->store->resign($seal['number'], $this->sign($seal, $this->settings->clavesHmac[0]));
                }
            }
        });
    }

    /**
     * The retention policy removes whole blocks: it returns up to where, so that the block in progress stays whole.
     * Must run inside the purge transaction.
     */
    public function retentionLimit(\DateTimeImmutable $cutoff): \DateTimeImmutable
    {
        $this->store->lock();
        $start = $this->store->startOfBlockAt($cutoff);
        $limit = null === $start ? $cutoff : min($cutoff, new \DateTimeImmutable($start, new \DateTimeZone('UTC')));
        $this->store->forgetUntil($limit);

        return $limit;
    }

    private function sealNext(\DateTimeImmutable $limit): bool
    {
        $this->store->lock();
        $last = $this->store->last();
        $first = $this->store->firstEventAfter(null === $last ? null : $last['to']);
        if (null === $first) {
            return false;
        }
        $utc = new \DateTimeZone('UTC');
        $firstAt = new \DateTimeImmutable($first, $utc);
        if ($firstAt >= $limit) {
            return false;
        }
        $from = null === $last ? $firstAt->modify('-1 second')->format(self::MOMENT) : $last['to'];
        $to = min($firstAt->modify('+1 day'), $limit)->format(self::MOMENT);
        $previous = $last['hash'] ?? self::START;
        [$hash, $events] = $this->digest($from, $to, $previous);
        $seal = ['number' => ($last['number'] ?? 0) + 1, 'from' => $from, 'to' => $to, 'events' => $events, 'previous' => $previous, 'hash' => $hash, 'mac' => '', 'status' => 'SEALED'];
        $seal['mac'] = $this->sign($seal, $this->settings->clavesHmac[0]);
        $this->store->add($seal);
        $this->transaction->alConfirmar(fn () => $this->logger->notice('audit.sealed', ['seal' => $seal['number'], 'events' => $events, 'hash' => $hash]));

        return true;
    }

    /** @param Seal $seal */
    private function intact(array $seal): bool
    {
        $before = $this->store->before($seal['number']);
        // The chain starts at the first seal, or where the retention policy left it.
        $linked = null === $before
            ? (1 === $seal['number'] && self::START === $seal['previous']) || $this->settings->auditoriaRetencionDias > 0
            : $before['number'] === $seal['number'] - 1 && $before['to'] === $seal['from'] && $before['hash'] === $seal['previous'];

        return $linked && $this->signed($seal) && [$seal['hash'], $seal['events']] === $this->digest($seal['from'], $seal['to'], $seal['previous']);
    }

    /** @param Seal $seal */
    private function signed(array $seal): bool
    {
        return array_any($this->settings->clavesHmac, fn (string $key): bool => hash_equals($this->sign($seal, $key), $seal['mac']));
    }

    /** @param Seal $seal */
    private function sign(array $seal, string $key): string
    {
        return hash_hmac('sha256', implode('|', ['audit-seal', $seal['number'], $seal['from'], $seal['to'], $seal['events'], $seal['hash']]), $key);
    }

    /** @return array{0: string, 1: int} summary of the interval and how many events it has */
    private function digest(string $from, string $to, string $previous): array
    {
        $hash = hash_init('sha256');
        hash_update($hash, $previous);
        $events = 0;
        foreach ($this->store->events($from, $to) as $event) {
            foreach ($event as $value) {
                // Length first: moving text from one column to the next also changes the summary.
                hash_update($hash, null === $value ? '-;' : \strlen((string) $value).':'.$value.';');
            }
            ++$events;
        }

        return [hash_final($hash), $events];
    }
}

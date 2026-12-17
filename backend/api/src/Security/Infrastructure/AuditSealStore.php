<?php

declare(strict_types=1);

namespace App\Security\Infrastructure;

use App\Dominio\Reloj;
use Doctrine\DBAL\Connection;

/**
 * The seals of the audit (SEC_AUDIT_SEAL) and the events each one covers. It runs without a user (scheduled task or
 * console), so row security lets it read every event.
 *
 * @phpstan-type Seal array{number: int, from: string, to: string, events: int, previous: string, hash: string, mac: string, status: string}
 */
final readonly class AuditSealStore
{
    private const string MOMENT = "'YYYY-MM-DD HH24:MI:SS.FF6'";
    private const string COLUMNS = 'SELECT ASL_SEAL, TO_CHAR(ASL_FROM, '.self::MOMENT.') AS STARTS, TO_CHAR(ASL_TO, '.self::MOMENT.') AS ENDS, '
        .'ASL_EVENTS, ASL_PREVIOUS_HASH, ASL_HASH, ASL_MAC, ASL_STATUS FROM SEC_AUDIT_SEAL ';

    public function __construct(private Connection $connection)
    {
    }

    /** Only one process seals or purges at a time; readers are not blocked. */
    public function lock(): void
    {
        $this->connection->executeStatement('LOCK TABLE SEC_AUDIT_SEAL IN EXCLUSIVE MODE');
    }

    /** @return Seal|null */
    public function last(): ?array
    {
        return $this->one(self::COLUMNS.'ORDER BY ASL_SEAL DESC FETCH FIRST 1 ROWS ONLY');
    }

    /** @return Seal|null the closest one before that number, whatever its number */
    public function before(int $number): ?array
    {
        return $this->one(self::COLUMNS.'WHERE ASL_SEAL < :n ORDER BY ASL_SEAL DESC FETCH FIRST 1 ROWS ONLY', ['n' => $number]);
    }

    /** @return list<Seal> those that have gone longest without being checked; every one if there is no limit */
    public function leastRecentlyVerified(?int $limit): array
    {
        return array_map(self::seal(...), $this->connection->fetchAllAssociative(self::COLUMNS.'ORDER BY ASL_VERIFIED_AT NULLS FIRST, ASL_SEAL'
            .(null === $limit ? '' : " FETCH FIRST {$limit} ROWS ONLY")));
    }

    /** The first event after that moment (null: the first of all). */
    public function firstEventAfter(?string $moment): ?string
    {
        $first = null === $moment
            ? $this->connection->fetchOne('SELECT TO_CHAR(MIN("AUD_Fecha_Hora"), '.self::MOMENT.') FROM "INV_AUDITORIA_SISTEMA"')
            : $this->connection->fetchOne('SELECT TO_CHAR(MIN("AUD_Fecha_Hora"), '.self::MOMENT.') FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Fecha_Hora" > TO_TIMESTAMP(:m, '.self::MOMENT.')', ['m' => $moment]);

        return \is_string($first) ? $first : null;
    }

    /** @return iterable<list<mixed>> every column of every event of the interval (excluding its start), always in the same order */
    public function events(string $from, string $to): iterable
    {
        return $this->connection->iterateNumeric('SELECT "AUD_Auditoria", TO_CHAR("AUD_Fecha_Hora", '.self::MOMENT.'), "AUD_Accion", "AUD_Entidad_Afectada", '
            .'"AUD_Snapshot_JSON", "AUD_IP_Origen", "AUD_User_Agent", "AUD_Sede", "USU_Usuario" FROM "INV_AUDITORIA_SISTEMA" '
            .'WHERE "AUD_Fecha_Hora" > TO_TIMESTAMP(:f, '.self::MOMENT.') AND "AUD_Fecha_Hora" <= TO_TIMESTAMP(:t, '.self::MOMENT.') ORDER BY "AUD_Fecha_Hora", "AUD_Auditoria"',
            ['f' => $from, 't' => $to]);
    }

    /** @param Seal $seal */
    public function add(array $seal): void
    {
        $this->connection->executeStatement('INSERT INTO SEC_AUDIT_SEAL (ASL_SEAL, ASL_FROM, ASL_TO, ASL_EVENTS, ASL_PREVIOUS_HASH, ASL_HASH, ASL_MAC) '
            .'VALUES (:n, TO_TIMESTAMP(:f, '.self::MOMENT.'), TO_TIMESTAMP(:t, '.self::MOMENT.'), :e, :p, :h, :m)',
            ['n' => $seal['number'], 'f' => $seal['from'], 't' => $seal['to'], 'e' => $seal['events'], 'p' => $seal['previous'], 'h' => $seal['hash'], 'm' => $seal['mac']]);
    }

    public function verified(int $number, bool $intact): void
    {
        $this->connection->executeStatement('UPDATE SEC_AUDIT_SEAL SET ASL_STATUS = :s, ASL_VERIFIED_AT = :at WHERE ASL_SEAL = :n',
            ['s' => $intact ? 'SEALED' : 'BROKEN', 'at' => Reloj::aBd(Reloj::ahora()), 'n' => $number]);
    }

    public function resign(int $number, string $mac): void
    {
        $this->connection->executeStatement('UPDATE SEC_AUDIT_SEAL SET ASL_MAC = :m WHERE ASL_SEAL = :n', ['m' => $mac, 'n' => $number]);
    }

    /** Where a purge up to `$cutoff` has to stop so as not to cut a block in two; null if no block goes beyond it. */
    public function startOfBlockAt(\DateTimeImmutable $cutoff): ?string
    {
        $start = $this->connection->fetchOne('SELECT TO_CHAR(MIN(ASL_FROM), '.self::MOMENT.') FROM SEC_AUDIT_SEAL WHERE ASL_TO > :c', ['c' => Reloj::aBd($cutoff)]);

        return \is_string($start) ? $start : null;
    }

    /** The blocks whose events the retention policy removed. */
    public function forgetUntil(\DateTimeImmutable $cutoff): void
    {
        // Like the events, the seals only go in PURGA mode, which lasts the Oracle session.
        $this->connection->executeStatement("BEGIN INV_CTX.modo('PURGA'); END;");
        try {
            $this->connection->executeStatement('DELETE FROM SEC_AUDIT_SEAL WHERE ASL_TO <= :c', ['c' => Reloj::aBd($cutoff)]);
        } finally {
            $this->connection->executeStatement('BEGIN INV_CTX.limpiar; END;');
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return Seal|null
     */
    private function one(string $sql, array $params = []): ?array
    {
        $row = $this->connection->fetchAssociative($sql, $params);

        return false === $row ? null : self::seal($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Seal
     */
    private static function seal(array $row): array
    {
        return ['number' => (int) $row['ASL_SEAL'], 'from' => (string) $row['STARTS'], 'to' => (string) $row['ENDS'], 'events' => (int) $row['ASL_EVENTS'],
            'previous' => (string) $row['ASL_PREVIOUS_HASH'], 'hash' => (string) $row['ASL_HASH'], 'mac' => (string) $row['ASL_MAC'], 'status' => (string) $row['ASL_STATUS']];
    }
}

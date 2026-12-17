<?php

declare(strict_types=1);

namespace App\Organizacion\Infrastructure;

use Doctrine\DBAL\Connection;

/** The mailbox of each account (App\Organizacion\AccountMailbox): all its SQL lives here. */
final readonly class AccountMailboxStore
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Accounts without an employee whose record still holds a real address: theirs is the same as the one of their
     * messages. With Microsoft or Google that address is how they sign in, so it is not given away.
     *
     * @return list<array{person: string, username: string, email: string}>
     */
    public function handable(): array
    {
        return array_map(static fn (array $r): array => ['person' => (string) $r['PERSON'], 'username' => (string) $r['USERNAME'], 'email' => (string) $r['EMAIL']],
            $this->connection->fetchAllAssociative('SELECT u."PER_Persona" "PERSON", u."USU_Username" "USERNAME", LOWER(TRIM(p."PER_Email_Corporativo")) "EMAIL" '
                .'FROM "INV_USUARIO" u JOIN "INV_PERSONA" p ON p."PER_Persona" = u."PER_Persona" WHERE LOWER(u."USU_Notification_Email") = LOWER(TRIM(p."PER_Email_Corporativo")) '
                .'AND u."USU_SSO_Habilitado" = 0 AND p."PER_AD_GUID" IS NULL'));
    }

    public function setPersonEmail(string $person, string $email): void
    {
        $this->connection->executeStatement('UPDATE "INV_PERSONA" SET "PER_Email_Corporativo" = :e WHERE "PER_Persona" = :p', ['e' => $email, 'p' => $person]);
    }

    public function setNotificationEmail(string $account, ?string $email): void
    {
        $this->connection->executeStatement('UPDATE "INV_USUARIO" SET "USU_Notification_Email" = :e WHERE "USU_Usuario" = :u', ['e' => $email, 'u' => $account]);
    }

    /** The record behind an administration account that belongs to no employee: without site, in the system's own department. */
    public function createHolder(string $person, string $name, string $username, string $email, int $department, int $position): void
    {
        $this->connection->executeStatement('INSERT INTO "INV_PERSONA" ("PER_Persona", "PER_Primer_Nombre", "PER_Primer_Apellido", "PER_Email_Corporativo", "PER_Estado", "DEP_Departamento", "CAR_Cargo") '
            .'VALUES (:id, :n, :a, :e, 1, :d, :c)', ['id' => $person, 'n' => $name, 'a' => $username, 'e' => $email, 'd' => $department, 'c' => $position]);
    }
}

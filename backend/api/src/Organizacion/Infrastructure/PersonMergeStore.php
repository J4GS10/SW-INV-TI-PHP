<?php

declare(strict_types=1);

namespace App\Organizacion\Infrastructure;

use App\Dominio\Reloj;
use Doctrine\DBAL\Connection;

/** What merging two people reads and writes (App\Organizacion\PersonMerge): all that SQL lives here. */
final readonly class PersonMergeStore
{
    private const string DOCUMENT = '"PER_National_Id_Country", "PER_National_Id_Enc", "PER_National_Id_Hash", "PER_National_Id_Hint"';

    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, mixed>|null the person with the names of what it refers to; null if it does not exist or was merged into another */
    public function person(string $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT p.*, d."DEP_Nombre", c."CAR_Nombre", s."SED_Nombre", pa."PAI_Nombre", '
            .'TRIM(j."PER_Primer_Nombre" || \' \' || j."PER_Primer_Apellido") AS "MANAGER" FROM "INV_PERSONA" p '
            .'LEFT JOIN "INV_DEPARTAMENTO" d ON d."DEP_Departamento" = p."DEP_Departamento" LEFT JOIN "INV_CARGO" c ON c."CAR_Cargo" = p."CAR_Cargo" '
            .'LEFT JOIN "INV_SEDE" s ON s."SED_Sede" = p."SED_Sede" LEFT JOIN "INV_PAIS" pa ON pa."PAI_Pais" = p."PER_PAI_Country" '
            .'LEFT JOIN "INV_PERSONA" j ON j."PER_Persona" = p."PER_Jefe" WHERE p."PER_Persona" = :id AND p."PER_Merged_Into" IS NULL', ['id' => $id]);

        return false === $row ? null : $row;
    }

    /** Both people, always in the same order: two crossed merges wait for each other instead of deadlocking. */
    public function lock(string $one, string $other): void
    {
        foreach ([min($one, $other), max($one, $other)] as $id) {
            $this->connection->fetchOne('SELECT 1 FROM "INV_PERSONA" WHERE "PER_Persona" = :id FOR UPDATE', ['id' => $id]);
        }
    }

    /** @return array<string, array{hash: string, hint: string}> issuing country => identity document, the current one and those of previous jobs */
    public function documents(string $person): array
    {
        $documents = [];
        foreach ($this->connection->fetchAllNumeric('SELECT PEM_NATIONAL_ID_COUNTRY, PEM_NATIONAL_ID_HASH, PEM_NATIONAL_ID_HINT FROM ORG_PREVIOUS_EMPLOYMENT '
            .'WHERE PEM_PER_PERSON = :p AND PEM_NATIONAL_ID_HASH IS NOT NULL UNION ALL '
            .'SELECT "PER_National_Id_Country", "PER_National_Id_Hash", "PER_National_Id_Hint" FROM "INV_PERSONA" WHERE "PER_Persona" = :p AND "PER_National_Id_Hash" IS NOT NULL',
            ['p' => $person]) as [$country, $hash, $hint]) {
            $documents[(string) $country] = ['hash' => (string) $hash, 'hint' => (string) $hint];
        }

        return $documents;
    }

    /** @return list<string> the software both people have an active seat of, from the same licence */
    public function sharedLicences(string $from, string $into): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT s."SOF_Nombre" FROM "INV_INSTALACION" a '
            .'JOIN "INV_INSTALACION" b ON b."LIC_Licencia" = a."LIC_Licencia" AND b."PER_Persona" = :i AND b."INS_Estado" = 1 '
            .'JOIN "INV_LICENCIA" l ON l."LIC_Licencia" = a."LIC_Licencia" JOIN "INV_SOFTWARE" s ON s."SOF_Software" = l."SOF_Software" '
            .'WHERE a."PER_Persona" = :f AND a."INS_Estado" = 1 ORDER BY s."SOF_Nombre"', ['f' => $from, 'i' => $into]));
    }

    /** @return array{id: string, username: string, role: string, active: bool}|null */
    public function account(string $person): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT "USU_Usuario", "USU_Username", "USU_Rol", "USU_Estado" FROM "INV_USUARIO" WHERE "PER_Persona" = :p', ['p' => $person]);

        return false === $row ? null : ['id' => (string) $row['USU_Usuario'], 'username' => (string) $row['USU_Username'],
            'role' => (string) $row['USU_Rol'], 'active' => 1 === (int) $row['USU_Estado']];
    }

    /** Each person takes the account of the other (or none). One statement: an account always has a person, and a person has one at most. */
    public function swapAccounts(string $one, string $other): void
    {
        $this->connection->executeStatement('UPDATE "INV_USUARIO" SET "PER_Persona" = CASE "PER_Persona" WHEN :a THEN :b ELSE :a END WHERE "PER_Persona" IN (:a, :b)',
            ['a' => $one, 'b' => $other]);
    }

    public function peopleManagedBy(string $manager, string $except): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM "INV_PERSONA" WHERE "PER_Jefe" = :m AND "PER_Persona" <> :e', ['m' => $manager, 'e' => $except]);
    }

    /** Whoever the absorbed person managed is managed by the target, and whoever was merged into the former follows it. */
    public function moveReferencesBetweenPeople(string $from, string $into): void
    {
        $this->connection->executeStatement('UPDATE "INV_PERSONA" SET "PER_Jefe" = :i WHERE "PER_Jefe" = :f AND "PER_Persona" <> :i', ['f' => $from, 'i' => $into]);
        $this->connection->executeStatement('UPDATE "INV_PERSONA" SET "PER_Merged_Into" = :i WHERE "PER_Merged_Into" = :f', ['f' => $from, 'i' => $into]);
    }

    /** The current job of a person becomes a previous one of `$into`: country, dates (YYYY-MM-DD the end, if known) and, if asked, its code and its document. */
    public function addPreviousEmployment(string $from, string $into, bool $withCode, bool $withDocument, string $user, ?string $endedOn = null): void
    {
        $this->connection->executeStatement('INSERT INTO ORG_PREVIOUS_EMPLOYMENT (PEM_PER_PERSON, PEM_PAI_COUNTRY, PEM_STARTED_ON, PEM_ENDED_ON, PEM_USU_CREATED_BY, PEM_EMPLOYEE_CODE, '
            .'PEM_NATIONAL_ID_COUNTRY, PEM_NATIONAL_ID_ENC, PEM_NATIONAL_ID_HASH, PEM_NATIONAL_ID_HINT) SELECT :i, "PER_PAI_Country", "PER_Employed_Since", TO_DATE(:e, \'YYYY-MM-DD\'), :u, '
            .($withCode ? '"PER_Employee_Code"' : 'NULL').', '.($withDocument ? self::DOCUMENT : 'NULL, NULL, NULL, NULL').' FROM "INV_PERSONA" WHERE "PER_Persona" = :f',
            ['f' => $from, 'i' => $into, 'u' => $user, 'e' => $endedOn]);
    }

    /** When the current job started (YYYY-MM-DD). */
    public function startEmployment(string $person, string $startedOn): void
    {
        $this->connection->executeStatement('UPDATE "INV_PERSONA" SET "PER_Employed_Since" = TO_DATE(:d, \'YYYY-MM-DD\') WHERE "PER_Persona" = :p', ['d' => $startedOn, 'p' => $person]);
    }

    /**
     * The absorbed person stays inactive, pointing to the target. It frees what nobody may repeat (employee code and
     * document) and follows the target's site, so that whoever sees one sees the history of both.
     */
    public function absorb(string $from, string $into, mixed $site, \DateTimeImmutable $now): void
    {
        $this->update($from, ['PER_Employee_Code' => null, 'PER_National_Id_Country' => null, 'PER_National_Id_Enc' => null, 'PER_National_Id_Hash' => null,
            'PER_National_Id_Hint' => null, 'PER_Jefe' => null, 'SED_Sede' => $site, 'PER_Estado' => 0, 'PER_Merged_Into' => $into,
            'PER_Merged_At' => Reloj::aBd($now), 'UPDATED_AT' => Reloj::aBd($now)]);
    }

    /** @param array<string, mixed> $values column => value; the column names come from the code */
    public function update(string $person, array $values): void
    {
        if ([] === $values) {
            return;
        }
        $sets = implode(', ', array_map(static fn (string $column): string => "\"{$column}\" = :{$column}", array_keys($values)));
        $this->connection->executeStatement("UPDATE \"INV_PERSONA\" SET {$sets} WHERE \"PER_Persona\" = :id", [...$values, 'id' => $person]);
    }
}

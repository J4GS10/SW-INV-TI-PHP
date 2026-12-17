<?php

declare(strict_types=1);

namespace App\Organizacion\Infrastructure;

use App\Dominio\Roles;
use Doctrine\DBAL\Connection;

/** What a new installation already has and what it still needs (App\Organizacion\InitialSetup). */
final readonly class SetupStore
{
    public function __construct(private Connection $connection)
    {
    }

    /** Two requests at once wait for each other here: only one appoints the IT lead. */
    public function lock(): void
    {
        $this->connection->fetchOne('SELECT 1 FROM "SYS_CONFIGURACION" WHERE "SYS_Configuracion" = 1 FOR UPDATE');
    }

    /** Active or not: an installation that ever had one is already set up. */
    public function everHadItAdministrator(): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM "INV_USUARIO" WHERE "USU_Rol" = :r FETCH FIRST 1 ROWS ONLY', ['r' => Roles::ADMIN_TI]);
    }

    public function departmentId(string $name): ?int
    {
        return $this->id('SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO" WHERE LOWER(TRIM("DEP_Nombre")) = LOWER(TRIM(:n))', $name);
    }

    public function positionId(string $name): ?int
    {
        return $this->id('SELECT MIN("CAR_Cargo") FROM "INV_CARGO" WHERE LOWER(TRIM("CAR_Nombre")) = LOWER(TRIM(:n))', $name);
    }

    /**
     * @param list<string> $ownDepartments the ones the system creates by itself: they do not count as the company's
     *
     * @return array{sites: bool, areas: bool, departments: bool, models: bool, people: bool, assets: bool}
     */
    public function progress(array $ownDepartments): array
    {
        $names = [];
        foreach ($ownDepartments as $i => $name) {
            $names["n{$i}"] = mb_strtolower($name);
        }
        $exists = fn (string $sql, array $parameters = []): bool => false !== $this->connection->fetchOne($sql.' FETCH FIRST 1 ROWS ONLY', $parameters);

        return [
            'sites' => $exists('SELECT 1 FROM "INV_SEDE"'),
            // The storeroom each site is created with is not a place where anybody works.
            'areas' => $exists('SELECT 1 FROM "INV_AREA" a LEFT JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" WHERE NVL(t."TAR_Codigo", \'-\') <> \'BODEGA\''),
            'departments' => $exists('SELECT 1 FROM "INV_DEPARTAMENTO" WHERE LOWER(TRIM("DEP_Nombre")) NOT IN (:'.implode(', :', array_keys($names)).')', $names),
            'models' => $exists('SELECT 1 FROM "INV_MODELO"'),
            'people' => $exists('SELECT 1 FROM "INV_PERSONA" p WHERE NOT EXISTS (SELECT 1 FROM "INV_USUARIO" u WHERE u."PER_Persona" = p."PER_Persona")'),
            'assets' => $exists('SELECT 1 FROM "INV_ACTIVO"'),
        ];
    }

    private function id(string $sql, string $name): ?int
    {
        $id = $this->connection->fetchOne($sql, ['n' => $name]);

        return false === $id || null === $id ? null : (int) $id;
    }
}

<?php

declare(strict_types=1);

namespace App\Duplicates\Infrastructure;

use App\Db\ClaveFlexible;
use App\Dominio\Ident;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;

/** The names already registered, to compare a new one with them. Table and column names come from the code. */
final readonly class ExistingNames
{
    public function __construct(private Connection $connection, private Alcance $scope)
    {
    }

    /** What two names share when they are the same (App\Db\ClaveFlexible). */
    public function key(string $name): string
    {
        return ClaveFlexible::texto($name);
    }

    /** @return list<array{id: int, name: string, active: bool}> without the ones merged into another */
    public function names(string $table, string $key, string $name, ?string $active = null, ?string $merged = null): array
    {
        return self::rows($this->connection->fetchAllAssociative(
            "SELECT \"{$key}\" AS \"id\", \"{$name}\" AS \"name\", ".(null === $active ? '1' : "\"{$active}\"")." AS \"active\" FROM \"{$table}\""
            .(null === $merged ? '' : " WHERE \"{$merged}\" IS NULL")." ORDER BY \"{$name}\""));
    }

    /** @return list<array{id: int, name: string, active: bool}> */
    public function models(int $brand): array
    {
        return self::rows($this->connection->fetchAllAssociative(
            'SELECT "MOD_Modelo" AS "id", "MOD_Nombre" AS "name", 1 AS "active" FROM "INV_MODELO" WHERE "MAR_Marca" = :b ORDER BY "MOD_Nombre"', ['b' => $brand]));
    }

    public function brandId(string $name): ?int
    {
        $id = $this->connection->fetchOne('SELECT "MAR_Marca" FROM "INV_MARCA" WHERE '.ClaveFlexible::igual('"MAR_Nombre"', ':n'), ['n' => $name]);

        return false === $id ? null : (int) $id;
    }

    /** @return list<array{id: string, email: string, names: array{0: string, 1: string, 2: string}, active: bool}> the people the current user may see */
    public function people(): array
    {
        [$sites, $siteParams] = $this->scope->filtroSede('p."SED_Sede"');
        [$visible, $visibleParams] = $this->scope->lectura('INV_PERSONA', 'p');

        return array_map(static fn (array $p): array => [
            'id' => Ident::aTexto((string) $p['PER_Persona']),
            'email' => mb_strtolower(trim((string) $p['PER_Email_Corporativo'])),
            'names' => [(string) $p['PER_Primer_Nombre'], (string) $p['PER_Primer_Apellido'], (string) $p['PER_Segundo_Apellido']],
            'active' => 1 === (int) $p['PER_Estado'],
        ], $this->connection->fetchAllAssociative(
            'SELECT p."PER_Persona", p."PER_Email_Corporativo", p."PER_Primer_Nombre", p."PER_Primer_Apellido", p."PER_Segundo_Apellido", p."PER_Estado" '
            .'FROM "INV_PERSONA" p WHERE p."PER_Merged_Into" IS NULL AND '.$sites.' AND '.$visible.' ORDER BY p."PER_Primer_Apellido", p."PER_Primer_Nombre"', [...$siteParams, ...$visibleParams]));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array{id: int, name: string, active: bool}>
     */
    private static function rows(array $rows): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'active' => 1 === (int) $r['active']], $rows);
    }
}

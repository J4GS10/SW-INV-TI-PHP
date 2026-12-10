<?php

declare(strict_types=1);

namespace App\Duplicates;

use App\Catalogo\RegistroCatalogos;
use App\Dominio\NameSimilarity;
use App\Dominio\Roles;
use App\Duplicates\Domain\DuplicateFound;
use App\Duplicates\Infrastructure\ExistingNames;

/**
 * Before creating master data: is it already there, deactivated or under a very similar name?
 * An exact and active repetition is not answered here: the use case refuses it with its own code.
 */
final readonly class DuplicateCheck
{
    public const string SUPPLIER = 'supplier';
    public const string BRAND = 'brand';
    public const string MODEL = 'model';
    /** Brand and model written by hand while completing a received unit. */
    public const string RECEIVED_MODEL = 'received_model';
    public const string DEPARTMENT = 'department';
    public const string POSITION = 'position';
    public const string PERSON = 'person';
    /** Any catalogue of the catalogue center (the `clave` of the route). */
    public const string CATALOG = 'catalog';

    private const int MAX_MATCHES = 5;

    public function __construct(private ExistingNames $existing)
    {
    }

    /** @param array<string, mixed> $body what the form sent, not validated yet */
    public function check(string $kind, array $body, ?string $catalog, string $role): ?DuplicateFound
    {
        $admin = \in_array($role, Roles::ADMIN, true);

        return match ($kind) {
            self::SUPPLIER => $this->named('INV_PROVEEDOR', 'PRV_Proveedor', 'PRV', self::text($body, 'PRV_Nombre'), true, \in_array($role, Roles::ESCRITURA_COMPRAS, true)
                ? static fn (int $id): array => ['url' => "/compras/proveedores/{$id}", 'data' => ['PRV_Activo' => true], 'record' => null] : null),
            self::BRAND => $this->brand(self::text($body, 'MAR_Nombre'), $admin),
            self::MODEL => $this->model(self::text($body, 'MOD_Nombre'), \is_int($body['MAR_Marca'] ?? null) ? $body['MAR_Marca'] : null),
            self::RECEIVED_MODEL => $this->receivedModel(self::text($body, 'brand'), self::text($body, 'model')),
            self::DEPARTMENT => $this->named('INV_DEPARTAMENTO', 'DEP_Departamento', 'DEP', self::text($body, 'DEP_Nombre'), false, $admin
                ? static fn (int $id): array => ['url' => "/org/departamentos/{$id}", 'data' => ['DEP_Activo' => true], 'record' => null] : null),
            self::POSITION => $this->compare('INV_CARGO', self::text($body, 'CAR_Nombre'), $this->existing->names('INV_CARGO', 'CAR_Cargo', 'CAR_Nombre')),
            self::PERSON => $this->person($body, $admin),
            self::CATALOG => $this->catalog((string) $catalog, self::text($body, 'nombre'), $role),
            default => throw new \LogicException("Unknown duplicate check: {$kind}"),
        };
    }

    private function brand(string $name, bool $admin): ?DuplicateFound
    {
        return $this->named('INV_MARCA', 'MAR_Marca', 'MAR', $name, true, $admin
            ? static fn (int $id): array => ['url' => "/catalogos/marcas/{$id}", 'data' => ['activo' => true], 'record' => "/cat/marcas/{$id}"] : null, true);
    }

    private function model(string $name, ?int $brand): ?DuplicateFound
    {
        return null === $brand ? null : $this->compare('INV_MODELO', $name, $this->existing->models($brand));
    }

    /** A new brand is compared with the brands; a known one, its model with the models of that brand. */
    private function receivedModel(string $brand, string $model): ?DuplicateFound
    {
        $known = '' === $brand ? null : $this->existing->brandId($brand);

        return null === $known
            ? $this->compare('INV_MARCA', $brand, $this->existing->names('INV_MARCA', 'MAR_Marca', 'MAR_Nombre', 'MAR_Activo', 'MAR_Fusionado_En'), true)
            : $this->model($model, $known);
    }

    private function catalog(string $key, string $name, string $role): ?DuplicateFound
    {
        $d = RegistroCatalogos::definicion($key);
        if ('marcas' === $key) {
            // The catalogue center answers with its own shape: no need to read the brand again.
            $found = $this->brand($name, \in_array($role, $d['roles'], true));

            return null === $found?->reactivate ? $found
                : new DuplicateFound($found->code, $found->table, $found->name, $found->matches, [...$found->reactivate, 'record' => null]);
        }

        return $this->named($d['tabla'], $d['pk'], $d['prefijo'], $name, false, \in_array($role, $d['roles'], true)
            ? static fn (int $id): array => ['url' => "/catalogos/{$key}/{$id}", 'data' => ['activo' => true], 'record' => null] : null, true);
    }

    /** @param array<string, mixed> $body */
    private function person(array $body, bool $admin): ?DuplicateFound
    {
        $full = [self::text($body, 'PER_Primer_Nombre'), self::text($body, 'PER_Primer_Apellido'), self::text($body, 'PER_Segundo_Apellido')];
        if ('' === $full[0] || '' === $full[1]) {
            return null;
        }
        $email = mb_strtolower(self::text($body, 'PER_Email_Corporativo'));
        $similar = [];
        foreach ($this->existing->people() as $person) {
            $match = ['name' => trim("{$person['names'][0]} {$person['names'][1]} {$person['names'][2]}"), 'active' => $person['active']];
            if ($email === $person['email']) {
                // Whoever creates accounts does not edit people: they get the usual «that e-mail exists».
                return $person['active'] || !$admin ? null : new DuplicateFound(DuplicateFound::INACTIVE, 'INV_PERSONA', $match['name'], [$match],
                    ['url' => "/org/personas/{$person['id']}", 'data' => ['PER_Estado' => true], 'record' => null]);
            }
            if (NameSimilarity::people($full, $person['names'])) {
                $similar[] = $match;
            }
        }

        return self::similar('INV_PERSONA', trim("{$full[0]} {$full[1]} {$full[2]}"), $similar);
    }

    /** @param (\Closure(int): array{url: string, data: array<string, true>, record: ?string})|null $reactivate null: this role cannot */
    private function named(string $table, string $key, string $prefix, string $name, bool $company, ?\Closure $reactivate, bool $mergeable = false): ?DuplicateFound
    {
        return $this->compare($table, $name, $this->existing->names($table, $key, "{$prefix}_Nombre", "{$prefix}_Activo", $mergeable ? "{$prefix}_Fusionado_En" : null), $company, $reactivate);
    }

    /**
     * @param list<array{id: int, name: string, active: bool}>                                        $existing
     * @param (\Closure(int): array{url: string, data: array<string, true>, record: ?string})|null $reactivate
     */
    private function compare(string $table, string $name, array $existing, bool $company = false, ?\Closure $reactivate = null): ?DuplicateFound
    {
        if ('' === $name) {
            return null;
        }
        $key = $this->existing->key($name);
        $similar = [];
        foreach ($existing as $row) {
            $match = ['name' => $row['name'], 'active' => $row['active']];
            if ($this->existing->key($row['name']) === $key) {
                return $row['active'] || null === $reactivate ? null
                    : new DuplicateFound(DuplicateFound::INACTIVE, $table, $row['name'], [$match], $reactivate($row['id']));
            }
            if (NameSimilarity::names($name, $row['name'], $company)) {
                $similar[] = $match;
            }
        }

        return self::similar($table, $name, $similar);
    }

    /** @param list<array{name: string, active: bool}> $matches */
    private static function similar(string $table, string $name, array $matches): ?DuplicateFound
    {
        return [] === $matches ? null : new DuplicateFound(DuplicateFound::SIMILAR, $table, $name, \array_slice($matches, 0, self::MAX_MATCHES));
    }

    /** @param array<string, mixed> $body */
    private static function text(array $body, string $field): string
    {
        return \is_string($body[$field] ?? null) ? mb_substr(trim($body[$field]), 0, 200) : '';
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\ExtraFunction;
use App\Dominio\Roles;
use App\Seguridad\Autenticado;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What each additional function opens, read from the controllers themselves. A route that starts accepting one
 * without being in this list fails here.
 */
final class ExtraFunctionsTest extends TestCase
{
    /** Every route that changes something (or answers to a POST) and that each function opens. */
    private const array WRITES = [
        'VIEW_INVENTORY' => ['POST /api/v1/core/activos/search'],
        'EXPORT_REPORTS' => [],
        'REGISTER_EMPLOYEES' => ['PATCH /api/v1/org/personas/{id}', 'POST /api/v1/org/personas'],
        'REGISTER_ASSETS' => ['POST /api/v1/core/activos'],
        'MANAGE_MODELS' => ['PATCH /api/v1/cat/marcas/{id}', 'PATCH /api/v1/cat/modelos/{id}', 'PATCH /api/v1/catalogos/{clave}/{item}',
            'POST /api/v1/cat/marcas', 'POST /api/v1/cat/modelos', 'POST /api/v1/catalogos/{clave}'],
        'MANAGE_LOCATIONS' => ['PATCH /api/v1/geo/areas/{id}', 'PATCH /api/v1/geo/edificios/{id}', 'PATCH /api/v1/geo/niveles/{id}',
            'POST /api/v1/geo/areas', 'POST /api/v1/geo/edificios', 'POST /api/v1/geo/niveles'],
        'MANAGE_CONSUMABLES' => ['PATCH /api/v1/consumibles/{id}', 'POST /api/v1/consumibles', 'PUT /api/v1/consumibles/{id}/compatibles'],
        'APPROVE_REQUESTS' => ['POST /api/v1/aprobaciones/{id}/anular', 'POST /api/v1/aprobaciones/{id}/aprobar', 'POST /api/v1/aprobaciones/{id}/rechazar'],
    ];

    public function testEachFunctionOpensOnlyItsOwnWrites(): void
    {
        $opened = array_fill_keys(ExtraFunction::values(), []);
        foreach ($this->routes() as [$method, $path, $rules]) {
            foreach (ExtraFunction::cases() as $function) {
                foreach ($function->roles() as $role) {
                    if ('GET' !== $method && !self::allowed($rules, $role) && self::allowed($rules, $role, $function)) {
                        $opened[$function->value]["{$method} {$path}"] = true;
                    }
                }
            }
        }
        foreach ($opened as $function => $writes) {
            $writes = array_keys($writes);
            sort($writes);
            self::assertSame(self::WRITES[$function], $writes, $function);
        }
    }

    public function testNoFunctionReachesAccountsOrTheSystem(): void
    {
        foreach ($this->routes() as [$method, $path, $rules]) {
            if (1 === preg_match('#^/api/v1/(org/usuarios|gov|directorio|sistema|system|config|me|auth)#', $path)) {
                foreach ($rules as $rule) {
                    self::assertSame([], $rule->functions, "{$method} {$path}");
                }
            }
        }
    }

    public function testOnlyOperatingRolesReceiveFunctions(): void
    {
        foreach (ExtraFunction::cases() as $function) {
            self::assertSame([], array_diff($function->roles(), [Roles::TECNICO, Roles::CONSULTA, Roles::COMPRAS]), $function->value);
        }
        self::assertSame([], ExtraFunction::effective(ExtraFunction::values(), Roles::SUPER_ADMIN));
        self::assertSame([ExtraFunction::ViewInventory], ExtraFunction::effective(['VIEW_INVENTORY', 'REGISTER_ASSETS', 'UNKNOWN'], Roles::COMPRAS));
    }

    /** @param list<Autenticado> $rules */
    private static function allowed(array $rules, string $role, ?ExtraFunction $function = null): bool
    {
        foreach ($rules as $rule) {
            if ([] !== $rule->roles && !\in_array($role, $rule->roles, true) && (null === $function || !\in_array($function, $rule->functions, true))) {
                return false;
            }
        }

        return [] !== $rules;
    }

    /** @return iterable<array{0: string, 1: string, 2: list<Autenticado>}> */
    private function routes(): iterable
    {
        $found = 0;
        foreach (glob(\dirname(__DIR__, 2).'/src/Controller/*.php') ?: [] as $file) {
            /** @var class-string $class */
            $class = 'App\\Controller\\'.basename($file, '.php');
            $reflection = new \ReflectionClass($class);
            $prefix = '';
            foreach ($reflection->getAttributes(Route::class) as $attribute) {
                $prefix = self::path($attribute->newInstance());
            }
            $ofClass = array_map(static fn (\ReflectionAttribute $a): Autenticado => $a->newInstance(), $reflection->getAttributes(Autenticado::class));
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $action) {
                $rules = [...$ofClass, ...array_map(static fn (\ReflectionAttribute $a): Autenticado => $a->newInstance(), $action->getAttributes(Autenticado::class))];
                foreach ($action->getAttributes(Route::class) as $attribute) {
                    $route = $attribute->newInstance();
                    foreach ($route->methods as $method) {
                        ++$found;
                        yield [$method, $prefix.self::path($route), $rules];
                    }
                }
            }
        }
        self::assertGreaterThan(200, $found, 'The routes were not read.');
    }

    private static function path(Route $route): string
    {
        return \is_string($route->path) ? $route->path : '';
    }
}

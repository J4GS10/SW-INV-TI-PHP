<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario;
use App\Tests\Soporte\PruebaApi;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Una instalación nueva solo tiene la cuenta raíz: todo lo que exige cada alta tiene que poder crearlo alguien que ya
 * exista, empezando por esa cuenta. Sin datos sembrados: cada paso usa solo lo que creó el anterior, por la API.
 */
final class FirstStepsTest extends PruebaApi
{
    /** Como en una instalación nueva: las cuentas de ADMIN_TI que dejaron otras pruebas no cuentan durante esta. */
    private function withoutItAdministrators(callable $steps): void
    {
        $c = D::conexion();
        $ids = $c->fetchFirstColumn('SELECT "USU_Usuario" FROM "INV_USUARIO" WHERE "USU_Rol" = \'ADMIN_TI\'');
        $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Rol" = \'CONSULTA\' WHERE "USU_Rol" = \'ADMIN_TI\'');
        try {
            $steps();
        } finally {
            foreach ($ids as $id) {
                $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Rol" = \'ADMIN_TI\' WHERE "USU_Usuario" = :id', ['id' => $id]);
            }
        }
    }

    public function testFromTheRootAccountAloneToTheFirstDelivery(): void
    {
        $this->withoutItAdministrators($this->firstSteps(...));
    }

    private function firstSteps(): void
    {
        $s = D::sufijo();
        $root = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));

        // La cuenta raíz solo designa al responsable de TI: sin sede, departamento ni cargo.
        self::assertSame(['pending' => true], $this->ok(200, 'GET', '/api/v1/org/setup/it-lead', null, $root));
        $lead = ['first_name' => 'Ana', 'last_name' => D::apellido(), 'email' => "ti{$s}@example.com", 'username' => "ti{$s}", 'language' => 'es'];
        // Un dato malo no deja nada a medias: ni cargo, ni persona, ni cuenta.
        $this->ok(422, 'POST', '/api/v1/org/setup/it-lead', [...$lead, 'email' => 'no-es-correo'], $root);
        $taken = D::crearUsuario(['rol' => 'CONSULTA']);
        self::assertSame('USERNAME_ALREADY_EXISTS', $this->detalle('POST', '/api/v1/org/setup/it-lead', [...$lead, 'username' => $taken['username']], $root)[1]);
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "INV_PERSONA" WHERE "PER_Email_Corporativo" = :c', ['c' => $lead['email']]));

        $appointed = $this->ok(201, 'POST', '/api/v1/org/setup/it-lead', $lead, $root);
        self::assertGreaterThanOrEqual(12, \strlen($appointed['temporary_password']));
        self::assertSame(['pending' => false], $this->ok(200, 'GET', '/api/v1/org/setup/it-lead', null, $root));
        self::assertSame([409, 'IT_LEAD_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/setup/it-lead', [...$lead, 'username' => "x{$s}", 'email' => "x{$s}@example.com"], $root));
        $account = D::conexion()->fetchAssociative('SELECT u."USU_Alcance_Global" G, u."USU_Debe_Cambiar_Password" C, p."PER_Persona" P, d."DEP_Nombre" D, c."CAR_Nombre" K FROM "INV_USUARIO" u '
            .'JOIN "INV_PERSONA" p ON p."PER_Persona" = u."PER_Persona" JOIN "INV_DEPARTAMENTO" d ON d."DEP_Departamento" = p."DEP_Departamento" '
            .'JOIN "INV_CARGO" c ON c."CAR_Cargo" = p."CAR_Cargo" WHERE u."USU_Username" = :u', ['u' => "ti{$s}"]);
        self::assertIsArray($account);
        self::assertSame([1, 1, 'Tecnología de la Información', 'Administrador de TI'], [(int) $account['G'], (int) $account['C'], $account['D'], $account['K']]);

        // El responsable de TI construye la empresa.
        D::conexion()->executeStatement('UPDATE "INV_USUARIO" SET "USU_Debe_Cambiar_Password" = 0 WHERE "USU_Username" = :u', ['u' => "ti{$s}"]);
        $it = $this->tokenDe(['username' => "ti{$s}"]);
        self::assertSame(['sites', 'areas', 'departments', 'models', 'people', 'assets'], array_keys($this->ok(200, 'GET', '/api/v1/org/setup/progress', null, $it)['steps']));
        $site = $this->ok(201, 'POST', '/api/v1/org/sedes', ['country' => 'GT', 'country_name' => 'Guatemala', 'region' => "Región {$s}", 'city' => "Ciudad {$s}", 'name' => "Sede {$s}"], $it)['SED_Sede'];
        $department = $this->ok(201, 'POST', '/api/v1/org/departamentos', ['DEP_Nombre' => "Operaciones {$s}"], $it)['DEP_Departamento'];
        $position = $this->ok(201, 'POST', '/api/v1/org/cargos', ['CAR_Nombre' => "Analista {$s}"], $it)['CAR_Cargo'];
        $employee = $this->person($it, $s, $department, $position, $site);
        $admin = ['token' => $it, 'person' => $employee];

        // …y llega hasta entregar un equipo.
        $building = $this->ok(201, 'POST', '/api/v1/geo/edificios', ['EDI_Nombre' => 'Central', 'SED_Sede' => $site], $admin['token'])['EDI_Edificio'];
        $floor = $this->ok(201, 'POST', '/api/v1/geo/niveles', ['NIV_Numero_Piso' => '1', 'EDI_Edificio' => $building], $admin['token'])['NIV_Nivel'];
        $area = $this->ok(201, 'POST', '/api/v1/geo/areas', ['ARE_Nombre' => "Oficina {$s}", 'NIV_Nivel' => $floor], $admin['token'])['ARE_Area'];
        $type = $this->ok(201, 'POST', '/api/v1/cat/tipos-activo', ['TAC_Nombre' => "Equipo {$s}", 'TAC_Prefijo' => strtoupper(substr(md5($s), 0, 5)), 'TAC_Clase' => 'COMPUTO'], $admin['token'])['TAC_Tipo_Activo'];
        $brand = $this->ok(201, 'POST', '/api/v1/cat/marcas', ['MAR_Nombre' => "Marca {$s}"], $admin['token'])['MAR_Marca'];
        $model = $this->ok(201, 'POST', '/api/v1/cat/modelos', ['MOD_Nombre' => "Modelo {$s}", 'MAR_Marca' => $brand, 'TAC_Tipo_Activo' => $type], $admin['token'])['MOD_Modelo'];
        $state = Inventario::estado('En Bodega'); // Estados y tipos de movimiento vienen con la instalación (SemillaMinima).
        $asset = $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => "SN-{$s}", 'ACT_Fecha_Compra' => '2026-01-15', 'MOD_Modelo' => $model,
            'TAC_Tipo_Activo' => $type, 'EOP_Estado_Operativo' => $state, 'SED_Sede' => $site], $admin['token'])['ACT_Activo'];
        $assignment = Inventario::movementType('Asignación');
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', ['ACT_Activo' => $asset, 'PER_Persona' => $admin['person'], 'ARE_Area' => $area,
            'TMO_Tipo_Movimiento' => $assignment, 'MOV_Motivo' => 'Primera entrega'], $admin['token']);
        $this->ok(201, 'POST', '/api/v1/consumibles', ['CON_Nombre' => "Tóner {$s}", 'SED_Sede' => $site], $admin['token']);
        $this->ok(201, 'POST', '/api/v1/network/ranges', ['site_id' => $site, 'name' => "Red {$s}", 'cidr' => '10.'.random_int(1, 250).'.'.random_int(1, 250).'.0/24'], $admin['token']);

        // TI registra a la persona, la raíz le da la cuenta y Compras registra su primer ingreso sin nada más que lo suyo.
        $buyer = $this->account($root, $it, 'COMPRAS', "{$s}c", $department, $position, $site);
        $supplier = $this->ok(201, 'POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => "Proveedor {$s}"], $buyer['token'])['PRV_Proveedor'];
        $this->ok(201, 'POST', '/api/v1/goods-receipts', ['supplier_id' => $supplier, 'document_number' => "F-{$s}", 'purchase_order' => 'OCGT26'.random_int(1000, 9999), 'received_date' => '2026-01-15',
            'site_id' => $site, 'currency' => 'GTQ', 'lines' => [['item_text' => 'Laptop', 'quantity' => 1, 'unit_cost' => '5000.00']]], $buyer['token']);
    }

    public function testTheSiteReusesKnownPlacesAndIsAllOrNothing(): void
    {
        $s = D::sufijo();
        $root = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $site = ['country' => 'gt', 'country_name' => 'Guatemala', 'region' => "Región {$s}", 'city' => "Ciudad {$s}", 'name' => "Sede {$s}"];
        $first = $this->ok(201, 'POST', '/api/v1/org/sedes', $site, $root);
        $second = $this->ok(201, 'POST', '/api/v1/org/sedes', [...$site, 'region' => strtoupper("  región {$s} "), 'name' => "Sede dos {$s}"], $root);
        self::assertSame($first['MUN_Municipio'], $second['MUN_Municipio']);
        self::assertContains(['iso' => 'GT', 'region' => "Región {$s}", 'city' => "Ciudad {$s}"], $this->ok(200, 'GET', '/api/v1/org/lugares', null, $root));

        self::assertSame([409, 'SITE_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/sedes', $site, $root));
        $this->ok(422, 'POST', '/api/v1/org/sedes', [...$site, 'region' => "Otra {$s}", 'name' => 'x'], $root);
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "INV_ESTADO" WHERE "EST_Nombre" = :n', ['n' => "Otra {$s}"]));
    }

    #[DataProvider('rolesWithoutStructure')]
    public function testOnlyWhoBuildsTheStructureCreatesIt(string $role): void
    {
        $token = $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true]));
        foreach (['/api/v1/org/sedes', '/api/v1/org/departamentos', '/api/v1/org/cargos'] as $route) {
            self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('POST', $route, [], $token), $route);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function rolesWithoutStructure(): iterable
    {
        foreach (['SUPER_ADMIN', 'ADMIN_SEGURIDAD', 'TECNICO', 'AUDITOR', 'CONSULTA', 'COMPRAS', 'ESCANER'] as $role) {
            yield $role => [$role];
        }
    }

    public function testOnlyTheRootAccountAppointsAndOnlyItSeesTheProgress(): void
    {
        foreach (['ADMIN_SEGURIDAD', 'ADMIN_TI', 'TECNICO', 'AUDITOR', 'CONSULTA', 'COMPRAS', 'ESCANER'] as $role) {
            $token = $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true]));
            self::assertSame(403, $this->pedir('POST', '/api/v1/org/setup/it-lead', [], $token)[0], $role);
            self::assertSame(403, $this->pedir('GET', '/api/v1/org/setup/it-lead', null, $token)[0], $role);
            self::assertSame('ADMIN_TI' === $role ? 200 : 403, $this->pedir('GET', '/api/v1/org/setup/progress', null, $token)[0], $role);
        }
        $local = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [D::crearSede('Local '.D::sufijo())]]));
        self::assertNull($this->ok(200, 'GET', '/api/v1/org/setup/progress', null, $local)['steps']);
        self::assertSame([403, 'GLOBAL_SCOPE_REQUIRED'], $this->detalle('POST', '/api/v1/org/sedes',
            ['country' => 'GT', 'country_name' => 'Guatemala', 'region' => 'Uno', 'city' => 'Dos', 'name' => 'Tres '.D::sufijo()], $local));
    }

    private function person(string $it, string $s, int $department, int $position, int $site): string
    {
        return $this->ok(201, 'POST', '/api/v1/org/personas', ['PER_Primer_Nombre' => 'Persona', 'PER_Primer_Apellido' => D::apellido(), 'PER_Email_Corporativo' => "p{$s}@example.com",
            'DEP_Departamento' => $department, 'CAR_Cargo' => $position, 'SED_Sede' => $site], $it)['PER_Persona'];
    }

    /** @return array{token: string, person: string} */
    private function account(string $root, string $it, string $role, string $s, int $department, int $position, int $site): array
    {
        $person = $this->person($it, $s, $department, $position, $site);
        $this->ok(201, 'POST', '/api/v1/org/usuarios', ['USU_Username' => "fs{$s}", 'USU_Password' => 'Clave#Temporal2026x', 'USU_Rol' => $role, 'PER_Persona' => $person, 'sedes' => [$site]], $root);
        D::conexion()->executeStatement('UPDATE "INV_USUARIO" SET "USU_Debe_Cambiar_Password" = 0 WHERE "USU_Username" = :u', ['u' => "fs{$s}"]);

        return ['token' => $this->tokenDe(['username' => "fs{$s}"]), 'person' => $person];
    }
}

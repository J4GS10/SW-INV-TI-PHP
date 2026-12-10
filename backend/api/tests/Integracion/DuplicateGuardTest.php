<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/** Creating what already exists: reactivate a deactivated record, confirm a similar name (against real Oracle). */
final class DuplicateGuardTest extends PruebaApi
{
    private const array CONFIRM = ['X-Confirm-Similar' => '1'];

    private string $admin;
    private string $purchasing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $this->purchasing = $this->tokenDe(D::crearUsuario(['rol' => 'COMPRAS', 'global' => true]));
    }

    public function testADeactivatedSupplierIsReactivatedInsteadOfRepeated(): void
    {
        $name = 'Distribuidora '.D::sufijo();
        $supplier = $this->ok(201, 'POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => $name], $this->purchasing);
        $this->ok(200, 'PATCH', "/api/v1/compras/proveedores/{$supplier['PRV_Proveedor']}", ['PRV_Activo' => false], $this->purchasing);

        [$status, $found] = $this->pedir('POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => strtoupper($name)], $this->purchasing, self::CONFIRM);
        self::assertSame([409, 'INACTIVE_DUPLICATE', $name], [$status, $found['detail'], $found['duplicate']['name']], 'Confirming does not create it twice either.');
        $edit = $found['duplicate']['reactivate'];
        $back = $this->ok(200, 'PATCH', '/api/v1'.$edit['url'], $edit['data'], $this->purchasing);
        self::assertSame([$supplier['PRV_Proveedor'], true], [$back['PRV_Proveedor'], $back['PRV_Activo']]);
        // Active again, it is a plain repetition.
        self::assertSame([409, 'SUPPLIER_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => $name], $this->purchasing));
    }

    public function testASimilarBrandNeedsAConfirmationThatIsAudited(): void
    {
        $n = D::sufijo();
        $this->ok(201, 'POST', '/api/v1/cat/marcas', ['MAR_Nombre' => "Kingston{$n}x Memorias {$n}"], $this->admin);
        $typo = ['MAR_Nombre' => "Kingston{$n}x Memoria {$n}"];
        [$status, $found] = $this->pedir('POST', '/api/v1/cat/marcas', $typo, $this->admin);
        self::assertSame([409, 'SIMILAR_NAME_EXISTS', [['name' => "Kingston{$n}x Memorias {$n}", 'active' => true]], null],
            [$status, $found['detail'], $found['duplicate']['matches'], $found['duplicate']['reactivate']]);
        $audited = fn (): int => D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'CONFIRM_SIMILAR\' AND "AUD_Snapshot_JSON" LIKE :n', ['n' => "%{$typo['MAR_Nombre']}%"]);
        self::assertSame(0, $audited());

        $key = ['Idempotency-Key' => bin2hex(random_bytes(16))];
        [$status, $brand] = $this->pedir('POST', '/api/v1/cat/marcas', $typo, $this->admin, [...self::CONFIRM, ...$key]);
        self::assertSame([201, 1], [$status, $audited()]);
        // The retry of a dropped answer gets the same brand and is not audited again.
        self::assertSame([[201, $brand], 1], [$this->pedir('POST', '/api/v1/cat/marcas', $typo, $this->admin, [...self::CONFIRM, ...$key]), $audited()]);
    }

    public function testADeactivatedBrandComesBackWithTheShapeOfItsForm(): void
    {
        $brand = $this->ok(201, 'POST', '/api/v1/cat/marcas', ['MAR_Nombre' => 'Marca '.D::sufijo()], $this->admin);
        $this->ok(200, 'PATCH', "/api/v1/catalogos/marcas/{$brand['MAR_Marca']}", ['activo' => false], $this->admin);
        [, $found] = $this->pedir('POST', '/api/v1/cat/marcas', ['MAR_Nombre' => $brand['MAR_Nombre']], $this->admin);
        self::assertSame('INACTIVE_DUPLICATE', $found['detail']);
        $edit = $found['duplicate']['reactivate'];
        $this->ok(200, 'PATCH', '/api/v1'.$edit['url'], $edit['data'], $this->admin);
        self::assertSame($brand['MAR_Nombre'], $this->ok(200, 'GET', '/api/v1'.$edit['record'], null, $this->admin)['MAR_Nombre']);
        // From the catalogue center there is nothing else to read: its edit already answers with its shape.
        $this->ok(200, 'PATCH', "/api/v1/catalogos/marcas/{$brand['MAR_Marca']}", ['activo' => false], $this->admin);
        [, $found] = $this->pedir('POST', '/api/v1/catalogos/marcas', ['nombre' => $brand['MAR_Nombre']], $this->admin);
        self::assertSame(['INACTIVE_DUPLICATE', null], [$found['detail'], $found['duplicate']['reactivate']['record']]);
    }

    public function testPeopleAreComparedByEmailAndName(): void
    {
        $surname = D::apellido();
        $site = D::crearSede('S '.D::sufijo());
        $department = $this->ok(201, 'POST', '/api/v1/org/departamentos', ['DEP_Nombre' => 'Depto '.D::sufijo()], $this->admin)['DEP_Departamento'];
        $position = $this->ok(201, 'POST', '/api/v1/org/cargos', ['CAR_Nombre' => 'Cargo '.D::sufijo()], $this->admin)['CAR_Cargo'];
        $person = fn (string $first, string $last, string $email): array => ['PER_Primer_Nombre' => $first, 'PER_Primer_Apellido' => $last, 'PER_Email_Corporativo' => $email,
            'DEP_Departamento' => $department, 'CAR_Cargo' => $position, 'SED_Sede' => $site];
        $email = D::sufijo().'@interval.com.gt';
        $first = $this->ok(201, 'POST', '/api/v1/org/personas', $person('Ramón', $surname, $email), $this->admin);

        $again = $person('Ramon', $surname, 'otro.'.$email);
        self::assertSame([409, 'SIMILAR_NAME_EXISTS'], $this->detalle('POST', '/api/v1/org/personas', $again, $this->admin));
        self::assertSame(201, $this->pedir('POST', '/api/v1/org/personas', $again, $this->admin, self::CONFIRM)[0]);

        $this->ok(200, 'PATCH', "/api/v1/org/personas/{$first['PER_Persona']}", ['PER_Estado' => false], $this->admin);
        [, $found] = $this->pedir('POST', '/api/v1/org/personas', $person('Ramón', $surname, strtoupper($email)), $this->admin);
        self::assertSame(['INACTIVE_DUPLICATE', "/org/personas/{$first['PER_Persona']}"], [$found['detail'], $found['duplicate']['reactivate']['url']]);
        // Whoever creates accounts cannot edit people: the usual answer, with nothing to reactivate.
        $iam = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN', 'global' => true]));
        self::assertSame([400, 'EMAIL_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/personas', $person('Ramón', $surname, $email), $iam));
    }
}

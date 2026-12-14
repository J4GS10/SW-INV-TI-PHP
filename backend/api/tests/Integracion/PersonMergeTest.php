<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/** Two records of the same person become one: what each had, their jobs in two countries and their accounts. */
final class PersonMergeTest extends PruebaApi
{
    private int $site;
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Personas '.D::sufijo());
        $this->admin = $this->token = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
    }

    public function testMergingMovesTheCustodyAndKeepsTheHistoryOfBoth(): void
    {
        [$from, $into, $employee] = [D::crearPersona($this->site, 'Jose'), D::crearPersona($this->site, 'José'), D::crearPersona($this->site, 'Eva')];
        $this->set($from, ['PER_Telefono_Pais' => '502', 'PER_Telefono_Numero' => '22220000', 'PER_Employee_Code' => $code = 'C'.strtoupper(D::sufijo())]);
        // Each one is the other's manager: nobody ends up managing themselves.
        $this->set($from, ['PER_Jefe' => $into]);
        $this->set($into, ['PER_Jefe' => $from]);
        $this->set($employee, ['PER_Jefe' => $from]);
        $asset = $this->assign($from);

        $preview = $this->ok(200, 'GET', $this->route($from, $into));
        self::assertSame(['INV_MOVIMIENTO.PER_Persona' => 1, 'INV_PERSONA.PER_Jefe' => 1], $preview['conteos']);
        // The accent is not a different name; the e-mail always is, and the phone and the code are added.
        self::assertSame(['email' => $this->email($into), 'phone' => null, 'employee_code' => null], array_column($preview['fields'], 'into', 'key'));
        self::assertSame([[], null], [$preview['clashes'], $preview['account']]);

        $body = [...$this->versions($preview), 'take' => ['email']];
        self::assertSame([422, 'CATALOG_MERGE_FIELD_INVALID'], $this->detalle('POST', $this->route($from, $into), [...$body, 'take' => ['position']]));
        self::assertSame([412, 'RECORD_CHANGED_BY_ANOTHER_USER'], $this->detalle('POST', $this->route($from, $into), [...$body, 'from_version' => 9999]));
        [$oldEmail, $otherEmail] = [$this->email($from), $this->email($into)];
        $this->ok(200, 'POST', $this->route($from, $into), $body);

        $merged = $this->ok(200, 'GET', $this->person($into));
        self::assertSame([$oldEmail, '+50222220000', $code, null, true], [$merged['PER_Email_Corporativo'], $merged['PER_Telefono_E164'], $merged['PER_Employee_Code'], $merged['PER_Jefe'], $merged['PER_Estado']]);
        $absorbed = $this->ok(200, 'GET', $this->person($from));
        self::assertSame([Ident::aTexto($into), false, $otherEmail, null], [$absorbed['PER_Merged_Into'], $absorbed['PER_Estado'], $absorbed['PER_Email_Corporativo'], $absorbed['PER_Employee_Code']]);
        self::assertSame(Ident::aTexto($into), $this->ok(200, 'GET', $this->person($employee))['PER_Jefe']);
        self::assertNotContains(Ident::aTexto($from), array_column($this->ok(200, 'GET', '/api/v1/org/personas'), 'PER_Persona'));

        // The kardex is not rewritten, and the file of whoever remains shows it.
        self::assertSame($from, D::conexion()->fetchOne('SELECT "KDX_Destino_Persona" FROM "INV_KARDEX" WHERE "ACT_Activo" = :a AND "KDX_Tipo" = \'ASIGNACION\'', ['a' => Ident::aHex($asset)]));
        self::assertTrue(I::cadenaKardexIntegra());
        $file = $this->ok(200, 'GET', '/api/v1/productividad/personas/'.Ident::aTexto($into).'/ficha');
        self::assertSame([[$asset], ['RECIBE']], [array_column($file['equipos'], 'ACT_Activo'), array_column($file['historial'], 'sentido')]);

        // It cannot come back, by hand or by mistake.
        self::assertSame([409, 'PERSON_MERGED'], $this->detalle('PATCH', $this->person($from), ['PER_Estado' => true]));
        self::assertSame([404, 'PERSON_NOT_FOUND'], $this->detalle('POST', $this->route($from, $into), $body));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'PERSON_MERGE\' AND JSON_VALUE("AUD_Snapshot_JSON", \'$.origen\') = :o',
            ['o' => Ident::aTexto($from)]));
    }

    public function testAJobInAnotherCountryBecomesAPreviousJobWithItsDocument(): void
    {
        $abroad = D::crearSedeEnOtroPais('Extranjero '.D::sufijo());
        [$from, $into] = [D::crearPersona($this->site), D::crearPersona($abroad)];
        [$oldCode, $newCode] = ['A'.strtoupper(D::sufijo()), 'B'.strtoupper(D::sufijo())];
        [$oldNumber, $newNumber] = [$this->number(), $this->number()];
        $this->ok(200, 'PATCH', $this->person($from), ['PER_Employee_Code' => $oldCode, 'national_id' => ['country' => 'ZQ', 'number' => $oldNumber]]);
        $this->ok(200, 'PATCH', $this->person($into), ['PER_Employee_Code' => $newCode, 'national_id' => ['country' => 'YQ', 'number' => $newNumber]]);

        $preview = $this->ok(200, 'GET', $this->route($from, $into));
        $fields = array_column($preview['fields'], 'from', 'key');
        self::assertSame([], $preview['clashes'], 'Documents of two countries are not a contradiction.');
        self::assertSame(['email', 'previous_employment'], array_keys($fields));
        self::assertStringContainsString($oldCode, $fields['previous_employment']);
        $this->ok(200, 'POST', $this->route($from, $into), $this->versions($preview));

        $merged = $this->ok(200, 'GET', $this->person($into));
        self::assertSame([$newCode, 'YQ', $abroad], [$merged['PER_Employee_Code'], $merged['PER_National_Id_Country'], $merged['SED_Sede']]);
        $jobs = $this->ok(200, 'GET', '/api/v1/productividad/personas/'.Ident::aTexto($into).'/ficha')['previous_employments'];
        self::assertSame([['País de pruebas', $oldCode, '•••• '.substr($oldNumber, -3)]], array_map(static fn (array $j): array => [$j['country'], $j['employee_code'], $j['national_id_hint']], $jobs));

        // The old document is still theirs: nobody else registers it.
        $other = D::crearPersona($this->site);
        self::assertSame([409, 'NATIONAL_ID_ALREADY_EXISTS'], $this->detalle('PATCH', $this->person($other), ['national_id' => ['country' => 'ZQ', 'number' => $oldNumber]]));

        // A third record with another document of that country is somebody else.
        $this->ok(200, 'PATCH', $this->person($other), ['national_id' => ['country' => 'ZQ', 'number' => $this->number()]]);
        $preview = $this->ok(200, 'GET', $this->route($other, $into));
        self::assertSame([['national_id', 'ZQ']], array_map(static fn (array $c): array => [$c['kind'], $c['name']], $preview['clashes']));
        self::assertSame([409, 'PERSON_MERGE_CONFLICT'], $this->detalle('POST', $this->route($other, $into), $this->versions($preview)));
    }

    public function testOneAccountRemainsAndTheOtherIsDeactivated(): void
    {
        $one = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]);
        $two = D::crearUsuario(['rol' => 'CONSULTA', 'sedes' => [$this->site]]);
        $token = $this->tokenDe($one);
        self::assertSame(200, $this->pedir('GET', '/api/v1/me', token: $token)[0]);

        $preview = $this->ok(200, 'GET', $this->route($one['persona'], $two['persona']));
        self::assertSame(['kept' => $two['username'], 'deactivated' => $one['username']], $preview['account']);
        $this->ok(200, 'POST', $this->route($one['persona'], $two['persona']), $this->versions($preview));
        self::assertSame([[0, $one['persona']], [1, $two['persona']]], [$this->account($one['id']), $this->account($two['id'])]);
        self::assertContains($this->pedir('GET', '/api/v1/me', token: $token)[0], [401, 403], 'Their session ends.');

        // Only the duplicate has an active account: that one stays, with the person who remains.
        $active = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]);
        $inactive = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site], 'activo' => false]);
        $preview = $this->ok(200, 'GET', $this->route($active['persona'], $inactive['persona']));
        self::assertSame(['kept' => $active['username'], 'deactivated' => null], $preview['account']);
        $this->ok(200, 'POST', $this->route($active['persona'], $inactive['persona']), $this->versions($preview));
        self::assertSame([[1, $inactive['persona']], [0, $active['persona']]], [$this->account($active['id']), $this->account($inactive['id'])]);
    }

    public function testProtectedAccountsStopTheMerge(): void
    {
        $person = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]])['persona'];
        $security = D::crearUsuario(['rol' => 'ADMIN_SEGURIDAD']);
        $self = D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]);
        $kinds = fn (string $from, string $into, string $token): array => array_column($this->ok(200, 'GET', $this->route($from, $into), token: $token)['clashes'], 'kind');

        self::assertSame(['account_protected'], $kinds($security['persona'], $person, $this->admin));
        // Nor does it move to a record whose e-mail somebody else controls.
        self::assertSame(['account_protected'], $kinds($security['persona'], D::crearPersona($this->site), $this->admin));
        self::assertSame(['account_own'], $kinds($self['persona'], $person, $this->tokenDe($self)));
        self::assertSame([], $kinds($self['persona'], D::crearPersona($this->site), $this->tokenDe($self)));
    }

    public function testTheEmailOfAnAccountIsNotChosenByWhoeverMerges(): void
    {
        $boss = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $mine = D::crearPersona($this->site);
        $preview = $this->ok(200, 'GET', $this->route($mine, $boss['persona']));
        self::assertSame([], $preview['clashes']);
        self::assertNotContains('email', array_column($preview['fields'], 'key'));
        self::assertSame([422, 'CATALOG_MERGE_FIELD_INVALID'], $this->detalle('POST', $this->route($mine, $boss['persona']), [...$this->versions($preview), 'take' => ['email']]));
        // Nor does a directory account bring its e-mail.
        $this->set($mine, ['PER_AD_GUID' => $mine]);
        self::assertSame(['account_protected'], array_column($this->ok(200, 'GET', $this->route($mine, $boss['persona']))['clashes'], 'kind'));

        // An account that changes record keeps its own e-mail.
        $technician = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]);
        [$into, $email] = [D::crearPersona($this->site), $this->email($technician['persona'])];
        $this->ok(200, 'POST', $this->route($technician['persona'], $into), $this->versions($this->ok(200, 'GET', $this->route($technician['persona'], $into))));
        self::assertSame([[1, $into], $email], [$this->account($technician['id']), $this->email($into)]);
    }

    public function testASeatOfTheSameLicenceStopsTheMerge(): void
    {
        [$from, $into] = [D::crearPersona($this->site), D::crearPersona($this->site)];
        $licence = $this->ok(201, 'POST', '/api/v1/soft/licencias', ['SOF_Software' => I::software(), 'TLI_Tipo_Licencia' => I::tipoLicencia(), 'LIC_Cantidad_Total' => 3])['LIC_Licencia'];
        foreach ([$from, $into] as $person) {
            $this->ok(201, 'POST', '/api/v1/soft/instalaciones', ['PER_Persona' => Ident::aTexto($person), 'LIC_Licencia' => $licence]);
        }
        self::assertSame(['licence'], array_column($this->ok(200, 'GET', $this->route($from, $into))['clashes'], 'kind'));

        $this->ok(200, 'POST', '/api/v1/soft/instalaciones/desinstalar', ['PER_Persona' => Ident::aTexto($from), 'LIC_Licencia' => $licence, 'motivo' => 'Duplicado']);
        $preview = $this->ok(200, 'GET', $this->route($from, $into));
        self::assertSame([], $preview['clashes']);
        $this->ok(200, 'POST', $this->route($from, $into), $this->versions($preview));
    }

    public function testOnlyAnITAdministratorWithEverySiteMergesPeople(): void
    {
        [$from, $into] = [D::crearPersona($this->site), D::crearPersona($this->site)];
        $local = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]]));
        self::assertSame([403, 'CATALOG_MERGE_REQUIRES_GLOBAL_SCOPE'], $this->detalle('GET', $this->route($from, $into), token: $local));
        foreach (['TECNICO', 'COMPRAS', 'AUDITOR'] as $role) {
            self::assertSame(403, $this->pedir('GET', $this->route($from, $into), token: $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true])))[0], $role);
        }
        self::assertSame([422, 'CATALOG_MERGE_SAME_ITEM'], $this->detalle('GET', $this->route($from, $from)));
        $this->set($into, ['PER_Estado' => 0]);
        self::assertSame([409, 'CATALOG_MERGE_TARGET_INACTIVE'], $this->detalle('GET', $this->route($from, $into)));
    }

    // ---- Support ----

    private function route(string $from, string $into): string
    {
        return $this->person($from).'/merge/'.Ident::aTexto($into);
    }

    private function person(string $id): string
    {
        return '/api/v1/org/personas/'.Ident::aTexto($id);
    }

    /**
     * @param array<string, mixed> $preview
     *
     * @return array<string, int>
     */
    private function versions(array $preview): array
    {
        return ['from_version' => $preview['from']['version'], 'into_version' => $preview['into']['version']];
    }

    /** @param array<string, int|string|null> $values */
    private function set(string $person, array $values): void
    {
        $sets = implode(', ', array_map(static fn (string $column): string => "\"{$column}\" = :{$column}", array_keys($values)));
        D::conexion()->executeStatement("UPDATE \"INV_PERSONA\" SET {$sets} WHERE \"PER_Persona\" = :p", [...$values, 'p' => $person]);
    }

    private function email(string $person): string
    {
        return (string) D::conexion()->fetchOne('SELECT "PER_Email_Corporativo" FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => $person]);
    }

    /** @return array{0: int, 1: string} whether the account is active and whose it is */
    private function account(string $id): array
    {
        $row = D::conexion()->fetchAssociative('SELECT "USU_Estado", "PER_Persona" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $id]);
        self::assertIsArray($row);

        return [(int) $row['USU_Estado'], (string) $row['PER_Persona']];
    }

    private function number(): string
    {
        return (string) random_int(1_000_000_000, 9_999_999_999);
    }

    /** @return string a new asset, held by that person */
    private function assign(string $person): string
    {
        $type = I::tipo('COMPUTO');
        $asset = (string) $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'UP-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => I::modelo($type),
            'TAC_Tipo_Activo' => $type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->site])['ACT_Activo'];
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', ['ACT_Activo' => $asset, 'PER_Persona' => Ident::aTexto($person), 'ARE_Area' => I::area($this->site),
            'TMO_Tipo_Movimiento' => I::movementType('Asignación'), 'MOV_Motivo' => 'Nuevo ingreso']);

        return $asset;
    }
}

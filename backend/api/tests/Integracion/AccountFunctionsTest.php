<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/** Additional functions of an account: who grants them, what they open, their limits and that they end at once. */
final class AccountFunctionsTest extends PruebaApi
{
    /** @return array{0: string, 1: array{id: string, username: string, persona: string, correo: string}, 2: string, 3: int} admin token, account, its token and its site */
    private function account(string $role, string ...$functions): array
    {
        $site = D::crearSede('Funciones '.D::sufijo());
        $admin = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN', 'global' => true]));
        $account = D::crearUsuario(['rol' => $role, 'sedes' => [$site]]);
        if ([] !== $functions) {
            $updated = $this->grant($admin, $account['id'], array_values($functions));
            self::assertEqualsCanonicalizing($functions, $updated['functions']);
        }

        return [$admin, $account, $this->tokenDe($account), $site];
    }

    /** @param array<string, mixed>|null $body */
    private function estado(string $method, string $path, string $token, ?array $body = null): int
    {
        return $this->pedir($method, $path, $body, $token)[0];
    }

    /**
     * @param list<string> $functions
     *
     * @return array<string, mixed>
     */
    private function grant(string $admin, string $account, array $functions): array
    {
        return $this->ok(200, 'PATCH', '/api/v1/org/usuarios/'.\App\Dominio\Ident::aTexto($account), ['functions' => $functions], $admin);
    }

    public function testAFunctionStartsAndEndsWithoutSigningInAgainAndIsAudited(): void
    {
        [$admin, $account, $token] = $this->account('COMPRAS');
        self::assertSame(403, $this->estado('GET', '/api/v1/core/activos', $token));

        $this->grant($admin, $account['id'], ['VIEW_INVENTORY']);
        self::assertSame(200, $this->estado('GET', '/api/v1/core/activos', $token));
        self::assertSame(['VIEW_INVENTORY'], $this->ok(200, 'GET', '/api/v1/me', null, $token)['functions']);
        // Ver no es operar.
        self::assertSame(403, $this->estado('POST', '/api/v1/trazabilidad/devolucion', $token));

        $this->grant($admin, $account['id'], []);
        self::assertSame(403, $this->estado('GET', '/api/v1/core/activos', $token));
        self::assertSame(2, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Entidad_Afectada" = \'INV_USUARIO\' AND "AUD_Accion" = \'UPDATE\' '
            .'AND DBMS_LOB.INSTR("AUD_Snapshot_JSON", :id) > 0 AND DBMS_LOB.INSTR("AUD_Snapshot_JSON", \'VIEW_INVENTORY\') > 0', ['id' => \App\Dominio\Ident::aTexto($account['id'])]));
    }

    public function testOnlyTheClosedListForTheRoleAndOnlyTheSystemAdministratorGrants(): void
    {
        [$admin, $account] = $this->account('CONSULTA');
        $path = '/api/v1/org/usuarios/'.\App\Dominio\Ident::aTexto($account['id']);
        self::assertSame([400, 'FUNCTION_NOT_ALLOWED_FOR_ROLE'], $this->detalle('PATCH', $path, ['functions' => ['APPROVE_REQUESTS']], $admin));
        self::assertSame([400, 'FUNCTION_NOT_ALLOWED_FOR_ROLE'], $this->detalle('PATCH', $path, ['USU_Rol' => 'ADMIN_SEGURIDAD', 'functions' => ['EXPORT_REPORTS']], $admin));
        self::assertSame(422, $this->estado('PATCH', $path, $admin, ['functions' => ['EVERYTHING']]));

        foreach (['ADMIN_TI', 'ADMIN_SEGURIDAD'] as $role) {
            self::assertSame(403, $this->estado('PATCH', $path, $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true])), ['functions' => []]), $role);
        }
    }

    public function testChangingTheRoleDropsWhatNoLongerFits(): void
    {
        [$admin, $account] = $this->account('TECNICO', 'MANAGE_LOCATIONS', 'REGISTER_EMPLOYEES');
        $after = $this->ok(200, 'PATCH', '/api/v1/org/usuarios/'.\App\Dominio\Ident::aTexto($account['id']), ['USU_Rol' => 'CONSULTA'], $admin);
        self::assertSame(['REGISTER_EMPLOYEES'], $after['functions']);
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM SEC_ACCOUNT_FUNCTION WHERE AFN_USU_ACCOUNT = :u', ['u' => $account['id']]));
    }

    public function testRegisteringEmployeesStaysInTheSitesAndLeavesOutTheirLeavingAndTheirDocument(): void
    {
        [, , $token, $site] = $this->account('CONSULTA', 'REGISTER_EMPLOYEES');
        $other = D::crearSede('Ajena '.D::sufijo());
        $reference = D::conexion()->fetchAssociative('SELECT "DEP_Departamento" D, "CAR_Cargo" C FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => D::crearPersona($site)]);
        self::assertIsArray($reference);
        $person = ['PER_Primer_Nombre' => 'Ana', 'PER_Primer_Apellido' => 'Funciones', 'PER_Email_Corporativo' => 'ana.'.D::sufijo().'@pruebas.local',
            'DEP_Departamento' => (int) $reference['D'], 'CAR_Cargo' => (int) $reference['C'], 'SED_Sede' => $site];
        self::assertSame(403, $this->estado('POST', '/api/v1/org/personas', $token, [...$person, 'SED_Sede' => $other, 'PER_Email_Corporativo' => 'x'.$person['PER_Email_Corporativo']]));
        self::assertSame(403, $this->estado('POST', '/api/v1/org/personas', $token, [...$person, 'national_id' => ['country' => 'GT', 'number' => '1234567890101']]));
        $id = $this->ok(201, 'POST', '/api/v1/org/personas', $person, $token)['PER_Persona'];
        $this->ok(200, 'PATCH', "/api/v1/org/personas/{$id}", ['PER_Segundo_Nombre' => 'Lucía'], $token);
        self::assertSame(403, $this->estado('PATCH', "/api/v1/org/personas/{$id}", $token, ['PER_Estado' => false]));
        self::assertSame(403, $this->estado('DELETE', "/api/v1/org/personas/{$id}", $token));
        self::assertSame(403, $this->estado('GET', "/api/v1/org/personas/{$id}/documento", $token));
    }

    public function testExportsHideWhatTheRoleDoesNotSee(): void
    {
        [, , $token] = $this->account('CONSULTA', 'EXPORT_REPORTS');
        $file = $this->archivo('GET', '/api/v1/export/activos.csv', null, $token);
        self::assertSame(200, $file->getStatusCode());
        $header = explode("\n", (string) $file->getContent())[0];
        self::assertStringContainsString('Vencimiento de garantía', $header);
        self::assertStringNotContainsString('Costo', $header);
        // Lo que no ve en pantalla tampoco lo descarga.
        self::assertSame(403, $this->estado('GET', '/api/v1/export/personas.csv', $token));
        self::assertSame(403, $this->estado('GET', '/api/v1/inventario/cierre-mensual.xlsx?anio=2026&mes=1', $token));
    }

    public function testManagingModelsDoesNotOpenTheOtherCatalogues(): void
    {
        [, , $token] = $this->account('COMPRAS', 'MANAGE_MODELS');
        $brand = $this->ok(201, 'POST', '/api/v1/cat/marcas', ['MAR_Nombre' => 'Marca '.D::sufijo()], $token);
        $this->ok(201, 'POST', '/api/v1/catalogos/marcas', ['nombre' => 'Otra '.D::sufijo()], $token);
        self::assertSame(403, $this->estado('POST', '/api/v1/catalogos/motivos-baja', $token, ['nombre' => 'Motivo '.D::sufijo()]));
        self::assertSame(403, $this->estado('DELETE', '/api/v1/cat/marcas/'.$brand['MAR_Marca'], $token));
    }

    public function testManagingConsumablesNeverWritesACostTheRoleDoesNotSee(): void
    {
        [, , $token, $site] = $this->account('TECNICO', 'MANAGE_CONSUMABLES');
        $name = 'Consumible '.D::sufijo();
        $this->ok(201, 'POST', '/api/v1/consumibles', ['CON_Nombre' => $name, 'CON_Categoria' => 'Otros', 'SED_Sede' => $site, 'CON_Stock_Actual' => 5, 'CON_Costo_Unitario' => '99.5', 'CON_Moneda' => 'GTQ'], $token);
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_CONSUMIBLE" WHERE "CON_Nombre" = :n AND "CON_Costo_Unitario" IS NULL', ['n' => $name]));
    }

    public function testNobodyApprovesTheirOwnRequestEvenWithTheFunction(): void
    {
        [, $account, $token, $site] = $this->account('TECNICO', 'APPROVE_REQUESTS');
        $request = static function (string $by, int $at): int {
            $summary = 'Solicitud '.D::sufijo();
            D::conexion()->executeStatement('INSERT INTO "INV_APROBACION" ("APR_Tipo", "APR_Estado", "APR_Payload", "APR_Resumen", "SED_Sede", "APR_Solicitante", "APR_Fecha_Solicitud") '
                .'VALUES (\'RECLASIFICACION\', \'PENDIENTE\', \'{}\', :r, :s, :u, SYS_EXTRACT_UTC(SYSTIMESTAMP))', ['r' => $summary, 's' => $at, 'u' => $by]);

            return D::contar('SELECT "APR_Aprobacion" FROM "INV_APROBACION" WHERE "APR_Resumen" = :r', ['r' => $summary]);
        };
        self::assertSame([403, 'CANNOT_APPROVE_OWN_REQUEST'], $this->detalle('POST', '/api/v1/aprobaciones/'.$request($account['id'], $site).'/aprobar', [], $token));
        // De otra persona en su sede: la resuelve. De otra sede: ni la encuentra.
        $colleague = D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]);
        $this->ok(200, 'POST', '/api/v1/aprobaciones/'.$request($colleague['id'], $site).'/rechazar', ['comentario' => 'No procede por ahora'], $token);
        self::assertSame(404, $this->estado('POST', '/api/v1/aprobaciones/'.$request($colleague['id'], D::crearSede('Ajena '.D::sufijo())).'/rechazar', $token, ['comentario' => 'No procede por ahora']));
    }
}

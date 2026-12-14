<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/** The same person goes on working in another country: their previous job is kept and their equipment is decided one by one. */
final class CountryChangeTest extends PruebaApi
{
    private int $site;
    private int $abroad;
    private int $area;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        I::movementType('Transferencia');
        $this->site = D::crearSede('Origen '.D::sufijo());
        $this->abroad = D::crearSedeEnOtroPais('Destino '.D::sufijo());
        $this->area = I::area($this->abroad);
        $this->token = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
    }

    public function testThePreviousJobIsKeptAndEachAssetIsDecidedSeparately(): void
    {
        $person = D::crearPersona($this->site, 'Ana');
        [$oldCode, $newCode] = ['A'.strtoupper(D::sufijo()), 'B'.strtoupper(D::sufijo())];
        $number = (string) random_int(1_000_000_000, 9_999_999_999);
        $this->ok(200, 'PATCH', $this->route($person), ['PER_Employee_Code' => $oldCode, 'national_id' => ['country' => 'ZQ', 'number' => $number]]);
        [$stays, $goes] = [$this->assign($person), $this->assign($person)];

        $r = $this->ok(200, 'PATCH', $this->route($person).'/country-change', ['site' => $this->abroad, 'started_on' => '2026-01-10', 'employee_code' => strtolower($newCode),
            'area' => $this->area, 'transfer' => [['asset' => $goes, 'basis' => 'OTHER', 'amount' => '750.5', 'currency' => 'USD']]]);
        self::assertSame([1, 1], [$r['transferred'], $r['kept']]);
        self::assertSame([$this->abroad, $newCode, null], [$r['person']['SED_Sede'], $r['person']['PER_Employee_Code'], $r['person']['PER_National_Id_Hint']]);

        $file = $this->ok(200, 'GET', '/api/v1/productividad/personas/'.Ident::aTexto($person).'/ficha');
        self::assertSame([['country' => 'País de pruebas', 'employee_code' => $oldCode, 'national_id_hint' => '•••• '.substr($number, -3), 'started_on' => null, 'ended_on' => '2026-01-09']],
            $file['previous_employments']);
        self::assertEqualsCanonicalizing([$stays, $goes], array_column($file['equipos'], 'ACT_Activo'), 'Both are still theirs.');
        self::assertSame([$this->site, $this->abroad], [$this->siteOf($stays), $this->siteOf($goes)]);
        self::assertTrue(I::cadenaKardexIntegra());

        // The agreed price stays: in the history of the asset, in its kardex (hidden from whoever sees no costs) and in the audit trail.
        $valuation = $this->ok(200, 'GET', "/api/v1/accounting/assets/{$goes}/valuation");
        $agreed = $valuation['transfers'][0];
        self::assertSame(['OTHER', '750.50', 'USD', '1200.00', $valuation['totals'][0]['book_value']],
            [$agreed['basis'], $agreed['price'], $agreed['currency'], $agreed['acquisition_cost'], $agreed['book_value']]);
        self::assertSame('1200.00', $valuation['asset']['acquisition_cost'], 'What it cost does not change.');
        self::assertSame([], $this->ok(200, 'GET', "/api/v1/accounting/assets/{$stays}/valuation")['transfers']);
        $transfer = fn (?string $token = null): mixed => array_column($this->ok(200, 'GET', "/api/v1/inventario/kardex?activo={$goes}&tipo=TRANSFERENCIA", token: $token)['items'], 'KDX_Costo')[0] ?? null;
        self::assertEqualsWithDelta(750.5, (float) $transfer(), 0.001);
        self::assertNull($transfer($this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'global' => true]))));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'COUNTRY_CHANGE\' AND JSON_VALUE("AUD_Snapshot_JSON", \'$.precios_acordados[0].precio\') = \'750.50\' '
            .'AND JSON_VALUE("AUD_Snapshot_JSON", \'$.id\') = :p', ['p' => Ident::aTexto($person)]));
        foreach (['UPDATE FIN_ASSET_TRANSFER SET FAT_AGREED_PRICE = 1', 'DELETE FROM FIN_ASSET_TRANSFER'] as $sql) {
            try {
                D::conexion()->executeStatement($sql);
                self::fail('The history of prices is not edited.');
            } catch (\Doctrine\DBAL\Exception $e) {
                self::assertStringContainsString('ORA-20090', $e->getMessage());
            }
        }

        // Back to the first country: their own document is accepted again, and both jobs are listed.
        $back = ['site' => $this->site, 'started_on' => '2026-02-01', 'employee_code' => $oldCode, 'national_id' => ['country' => 'ZQ', 'number' => $number]];
        self::assertSame([422, 'COUNTRY_CHANGE_DATE_INVALID'], $this->detalle('PATCH', $this->route($person).'/country-change', [...$back, 'started_on' => '2026-01-10']));
        $this->ok(200, 'PATCH', $this->route($person).'/country-change', $back);
        $jobs = $this->ok(200, 'GET', '/api/v1/productividad/personas/'.Ident::aTexto($person).'/ficha')['previous_employments'];
        self::assertSame([['2026-01-10', '2026-01-31'], [null, '2026-01-09']], array_map(static fn (array $j): array => [$j['started_on'], $j['ended_on']], $jobs));
        self::assertSame(2, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'COUNTRY_CHANGE\' AND JSON_VALUE("AUD_Snapshot_JSON", \'$.id\') = :p',
            ['p' => Ident::aTexto($person)]));
    }

    public function testWhatDoesNotFitChangesNothing(): void
    {
        $person = D::crearPersona($this->site);
        $somebodyElse = $this->assign(D::crearPersona($this->site));
        $own = $this->assign($person);
        $job = ['site' => $this->abroad, 'started_on' => '2026-01-10'];
        $try = fn (array $change, ?string $token = null): array => $this->detalle('PATCH', $this->route($person).'/country-change', [...$job, ...$change], $token);

        self::assertSame([409, 'COUNTRY_CHANGE_SAME_COUNTRY'], $try(['site' => D::crearSede('Misma '.D::sufijo())]));
        self::assertSame([422, 'COUNTRY_CHANGE_DATE_INVALID'], $try(['started_on' => '2099-01-01']));
        $at = static fn (string $asset, array $price = ['basis' => 'BOOK_VALUE']): array => [['asset' => $asset, ...$price]];
        self::assertSame([409, 'COUNTRY_CHANGE_ASSET_NOT_IN_CUSTODY'], $try(['area' => $this->area, 'transfer' => $at($somebodyElse)]));
        self::assertSame([422, 'COUNTRY_CHANGE_AREA_REQUIRED'], $try(['transfer' => $at($own)]));
        self::assertSame([422, 'COUNTRY_CHANGE_AREA_REQUIRED'], $try(['transfer' => $at($own), 'area' => I::area($this->site)]));
        self::assertSame([422, 'TRANSFER_PRICE_REQUIRED'], $try(['area' => $this->area, 'transfer' => $at($own, [])]));
        self::assertSame([422, 'TRANSFER_PRICE_AMOUNT_REQUIRED'], $try(['area' => $this->area, 'transfer' => $at($own, ['basis' => 'OTHER'])]));
        self::assertSame([422, 'VALIDATION_ERROR'], $try(['area' => $this->area, 'transfer' => $at($own, ['basis' => 'OTHER', 'amount' => '-1', 'currency' => 'USD'])]));
        self::assertSame(403, $try([], $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'global' => true])))[0]);
        self::assertSame(403, $try([], $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]])))[0], 'Both sites must be theirs.');

        self::assertSame($this->site, $this->ok(200, 'GET', $this->route($person))['SED_Sede']);
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM ORG_PREVIOUS_EMPLOYMENT WHERE PEM_PER_PERSON = :p', ['p' => $person]));
    }

    public function testTheTransferReportIsOnlyForWhoSeesTheValueOfEachAsset(): void
    {
        $asset = $this->assign(D::crearPersona($this->site));
        $route = '/api/v1/accounting/transfer-report?lang=es&assets[]='.$asset;
        self::assertSame(200, $this->pedir('GET', $route)[0]);
        self::assertSame('application/pdf', $this->cliente->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->cliente->getResponse()->getContent());
        foreach (['TECNICO', 'COMPRAS'] as $role) {
            self::assertSame(403, $this->pedir('GET', $route, token: $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true])))[0], $role);
        }
        self::assertSame(422, $this->pedir('GET', '/api/v1/accounting/transfer-report')[0]);
    }

    private function route(string $person): string
    {
        return '/api/v1/org/personas/'.Ident::aTexto($person);
    }

    private function siteOf(string $asset): int
    {
        return (int) D::conexion()->fetchOne('SELECT "SED_Sede" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($asset)]);
    }

    /** @return string a new asset, held by that person */
    private function assign(string $person): string
    {
        $type = I::tipo('COMPUTO');
        $asset = (string) $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'CP-'.D::sufijo(), 'ACT_Fecha_Compra' => '2025-01-01', 'ACT_Costo' => 1200.0,
            'ACT_Moneda' => 'USD', 'MOD_Modelo' => I::modelo($type), 'TAC_Tipo_Activo' => $type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->site])['ACT_Activo'];
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', ['ACT_Activo' => $asset, 'PER_Persona' => Ident::aTexto($person), 'ARE_Area' => I::area($this->site),
            'TMO_Tipo_Movimiento' => I::movementType('Asignación'), 'MOV_Motivo' => 'Nuevo ingreso']);

        return $asset;
    }
}

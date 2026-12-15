<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Alerts\Application\WeeklyDigest;
use App\Correo\Plantillas;
use App\Seguridad\UsuarioActual;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/** Each role sees what it can put in order, and a pair that is not the same record is set aside for everybody. */
final class DataQualityTest extends PruebaApi
{
    private const string ROUTE = '/api/v1/data-quality';

    private int $site;
    private string $admin;
    private string $purchasing;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Calidad '.D::sufijo());
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $this->purchasing = $this->tokenDe(D::crearUsuario(['rol' => 'COMPRAS', 'global' => true]));
    }

    public function testEachRoleSeesOnlyWhatItCanPutInOrder(): void
    {
        $technician = ['assets_without_serial', 'missing_specifications', 'ip_out_of_range', 'extensions_without_device'];
        $seen = fn (string $token): array => [array_column(($r = $this->ok(200, 'GET', self::ROUTE, token: $token))['checks'], 'key'), array_column($r['duplicates'], 'kind')];

        self::assertSame([[], ['supplier']], $seen($this->purchasing));
        self::assertSame([$technician, []], $seen($this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]))));
        [$checks, $kinds] = $seen($this->admin);
        self::assertCount(10, $checks);
        self::assertSame(['brand', 'model', 'component', 'person'], $kinds);
        // Merging moves records of every site: without global scope there is nothing to merge.
        self::assertSame([], $seen($this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site]])))[1]);
        foreach (['AUDITOR', 'CONSULTA', 'ESCANER', 'SUPER_ADMIN'] as $role) {
            self::assertSame(403, $this->pedir('GET', self::ROUTE, token: $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true])))[0], $role);
        }
    }

    public function testATechnicianSeesTheProblemsOfTheirSitesOnly(): void
    {
        $technician = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]));
        $other = D::crearSede('Calidad B '.D::sufijo());
        $type = I::tipo('COMPUTO');
        $create = fn (int $site): array => $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'DQ-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01',
            'MOD_Modelo' => I::modelo($type), 'TAC_Tipo_Activo' => $type, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $site], $this->admin);
        [$mine, $theirs] = [$create($this->site), $create($other)];
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Serie_Fabricante" = "ACT_Codigo_Interno" WHERE "ACT_Activo" IN (:a, :b)',
            ['a' => str_replace('-', '', $mine['ACT_Activo']), 'b' => str_replace('-', '', $theirs['ACT_Activo'])]);
        $this->ok(201, 'POST', '/api/v1/network/ranges', ['site_id' => $this->site, 'name' => 'Oficina', 'cidr' => '10.20.30.0/24'], $this->admin);
        foreach (['10.20.30.9', '192.168.1.9'] as $ip) {
            $this->ok(201, 'POST', "/api/v1/network/assets/{$mine['ACT_Activo']}/interfaces", ['kind' => 'ETHERNET', 'ip_mode' => 'STATIC', 'ip' => $ip], $technician);
        }
        foreach ([$this->site, $other] as $site) {
            $this->ok(201, 'POST', '/api/v1/extensions', ['site_id' => $site, 'number' => '4001', 'position' => 'Recepción'], $this->admin);
        }

        $checks = array_column($this->ok(200, 'GET', self::ROUTE, token: $technician)['checks'], null, 'key');
        self::assertSame([$mine['ACT_Codigo_Interno']], array_column($checks['assets_without_serial']['items'], 'title'));
        self::assertSame([['asset', $mine['ACT_Activo'], '192.168.1.9']], array_map(static fn (array $i): array => [$i['type'], $i['id'], $i['detail']], $checks['ip_out_of_range']['items']));
        self::assertSame(['4001'], array_column($checks['extensions_without_device']['items'], 'title'));
        self::assertSame(1, $checks['extensions_without_device']['total']);
    }

    public function testAPairThatIsNotTheSameIsSetAsideForEverybodyUntilANameChanges(): void
    {
        $name = 'Comercial '.ucfirst(D::apellido());
        [$one, $two] = [$this->supplier($name), $this->supplier($name.', S.A.')];
        $pair = $this->pair($one, $two);
        self::assertNotNull($pair);
        self::assertSame([(string) $two, (string) $one], [$pair['from']['id'], $pair['into']['id']], 'The newest one is merged into the other.');

        $body = ['kind' => 'supplier', 'one' => (string) $one, 'other' => (string) $two];
        self::assertSame([404, 'DUPLICATE_PAIR_NOT_FOUND'], $this->detalle('POST', self::ROUTE.'/distinct', $body, $this->admin), 'Suppliers are not of IT.');
        $this->ok(204, 'POST', self::ROUTE.'/distinct', $body, $this->purchasing);
        self::assertSame([404, 'DUPLICATE_PAIR_NOT_FOUND'], $this->detalle('POST', self::ROUTE.'/distinct', $body, $this->purchasing), 'Already set aside.');

        // Also for the others, with who and when.
        $colleague = $this->tokenDe(D::crearUsuario(['rol' => 'COMPRAS', 'global' => true]));
        self::assertNull($this->pair($one, $two, $colleague));
        $aside = $this->pair($one, $two, $colleague, 'set_aside');
        self::assertNotNull($aside);
        self::assertNotSame('', $aside['by']);
        self::assertNotNull($aside['at']);

        // It can be shown again, whatever the order of the two.
        $this->ok(204, 'POST', self::ROUTE.'/distinct/restore', [...$body, 'one' => $body['other'], 'other' => $body['one']], $colleague);
        self::assertSame([404, 'DUPLICATE_PAIR_NOT_FOUND'], $this->detalle('POST', self::ROUTE.'/distinct/restore', $body, $colleague));
        self::assertNotNull($this->pair($one, $two));

        // And it comes back by itself if one of the names changes.
        $this->ok(204, 'POST', self::ROUTE.'/distinct', $body, $this->purchasing);
        D::conexion()->executeStatement('UPDATE "INV_PROVEEDOR" SET "PRV_Nombre" = :n WHERE "PRV_Proveedor" = :id', ['n' => $name.' Ltda.', 'id' => $two]);
        self::assertNotNull($this->pair($one, $two));
        $this->ok(204, 'POST', self::ROUTE.'/distinct', $body, $this->purchasing);
        self::assertNull($this->pair($one, $two));
        self::assertSame(3, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'DUPLICATE_SET_ASIDE\' AND JSON_VALUE("AUD_Snapshot_JSON", \'$.second_name\') LIKE :n '
            .'OR "AUD_Accion" = \'DUPLICATE_SET_ASIDE\' AND JSON_VALUE("AUD_Snapshot_JSON", \'$.first_name\') LIKE :n', ['n' => $name.'%']));

        // Without global scope nobody decides for the rest of the sites.
        $local = $this->tokenDe(D::crearUsuario(['rol' => 'COMPRAS', 'sedes' => [$this->site]]));
        self::assertSame([403, 'GLOBAL_SCOPE_REQUIRED'], $this->detalle('POST', self::ROUTE.'/distinct', $body, $local));
    }

    public function testOnceMergedThePairIsGone(): void
    {
        $name = 'Distribuidora '.ucfirst(D::apellido());
        [$one, $two] = [$this->supplier($name), $this->supplier($name.', S.A.')];
        self::assertNotNull($this->pair($one, $two));
        $route = "/api/v1/compras/proveedores/{$two}/merge/{$one}";
        $preview = $this->ok(200, 'GET', $route, token: $this->purchasing);
        $this->ok(200, 'POST', $route, ['from_version' => $preview['from']['version'], 'into_version' => $preview['into']['version'], 'take' => []], $this->purchasing);
        self::assertNull($this->pair($one, $two));
    }

    public function testTheWeeklyDigestTellsEachPersonOnlyWhatTheyCanFix(): void
    {
        $name = 'Importadora '.ucfirst(D::apellido());
        $this->supplier($name);
        $this->supplier($name.', S.A.');
        $this->ok(201, 'POST', '/api/v1/extensions', ['site_id' => $this->site, 'number' => '4100', 'position' => 'Bodega'], $this->admin);
        $users = [];
        foreach ([['TECNICO', ['sedes' => [$this->site]]], ['COMPRAS', ['global' => true]], ['COMPRAS', ['sedes' => [$this->site]]], ['AUDITOR', ['global' => true]]] as [$role, $scope]) {
            $users[] = D::crearUsuario(['rol' => $role, ...$scope])['id'];
        }

        self::servicio(UsuarioActual::class)->reset(); // the worker has no user
        self::servicio(WeeklyDigest::class)->send();

        $sent = array_map(static function (string $user): ?array {
            $detail = D::conexion()->fetchOne('SELECT NTF_DETAIL FROM ALR_NOTIFICATION WHERE NTF_USU_USER = :u AND NTF_KIND = :k', ['u' => $user, 'k' => WeeklyDigest::QUALITY]);

            return false === $detail ? null : json_decode((string) $detail, true, flags: \JSON_THROW_ON_ERROR);
        }, $users);
        self::assertSame(['count' => 1, 'checks' => ['extensions_without_device' => 1]], $sent[0]);
        self::assertSame(['duplicates'], array_keys($sent[1]['checks'] ?? []));
        self::assertGreaterThanOrEqual(1, $sent[1]['count'] ?? 0);
        self::assertNull($sent[2], 'Without global scope it cannot merge.');
        self::assertNull($sent[3], 'The auditor only reads.');
    }

    public function testTheDigestEmailShowsOnlyItsSections(): void
    {
        $render = static fn (array $context): array => self::servicio(Plantillas::class)->renderizar('resumen_avisos', $context);
        [$subject, $html] = $render(['total' => 0, 'items' => [], 'registros' => 2, 'resumen' => '2 datos por ordenar', 'calidad' => [['nombre' => 'Extensiones sin aparato', 'total' => 2]]]);
        self::assertStringContainsString('2 datos por ordenar', $subject);
        self::assertStringContainsString('Extensiones sin aparato', $html);
        self::assertStringNotContainsString('siguen abiertos', $html);
    }

    /** @return array<string, mixed>|null */
    private function pair(int $one, int $two, ?string $token = null, string $list = 'duplicates'): ?array
    {
        $r = $this->ok(200, 'GET', self::ROUTE, token: $token ?? $this->purchasing);
        $pairs = 'duplicates' === $list ? array_merge(...array_column($r['duplicates'], 'pairs')) : $r[$list];
        $ids = [(string) $one, (string) $two];

        return array_find($pairs, static fn (array $p): bool => [] === array_diff($ids, [$p['from']['id'], $p['into']['id']]));
    }

    private function supplier(string $name): int
    {
        $id = I::proveedor();
        D::conexion()->executeStatement('UPDATE "INV_PROVEEDOR" SET "PRV_Nombre" = :n WHERE "PRV_Proveedor" = :id', ['n' => $name, 'id' => $id]);

        return $id;
    }
}

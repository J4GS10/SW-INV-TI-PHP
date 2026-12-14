<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Db\Unicidad;
use App\Dominio\Ident;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Network interfaces, ranges and phone extensions: what Oracle guarantees (one MAC in the company, one address and
 * one extension per site) and what happens when the device changes site or leaves.
 */
final class NetworkTest extends PruebaApi
{
    private int $site;
    private int $otherSite;
    private int $type;
    private int $model;
    private string $admin;
    private string $technician;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->site = D::crearSede('Red '.D::sufijo());
        $this->otherSite = D::crearSede('Red B '.D::sufijo());
        $this->type = I::tipo('COMPUTO');
        $this->model = I::modelo($this->type);
        $this->admin = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->site, $this->otherSite]]));
        $this->technician = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->site]]));
    }

    public function testAMacIsOneInTheCompanyAndAnAddressOneInItsSite(): void
    {
        [$asset, $mac, $ip] = [$this->asset($this->site), self::mac(), self::ip()];
        $saved = $this->add($asset, ['kind' => 'ETHERNET', 'mac' => strtolower(str_replace(':', '-', $mac)), 'ip_mode' => 'RESERVED', 'ip' => $ip], $this->technician);
        self::assertSame([$mac, $ip, false], [$saved['mac'], $saved['ip'], $saved['out_of_range']]);
        // A second card on the same device.
        $wifi = $this->add($asset, ['kind' => 'WIFI', 'mac' => self::mac(), 'ip_mode' => 'DHCP', 'ip' => '10.9.9.9']);
        self::assertNull($wifi['ip']);
        self::assertCount(2, $this->ok(200, 'GET', "/api/v1/network/assets/{$asset}/interfaces", token: $this->technician));

        $other = $this->asset($this->otherSite);
        $path = "/api/v1/network/assets/{$other}/interfaces";
        self::assertSame([409, 'MAC_ADDRESS_ALREADY_EXISTS'], $this->detalle('POST', $path, ['kind' => 'ETHERNET', 'mac' => $mac, 'ip_mode' => 'DHCP'], $this->admin));
        // The network of another site may use the same address; the same site may not.
        $this->add($other, ['kind' => 'ETHERNET', 'mac' => self::mac(), 'ip_mode' => 'RESERVED', 'ip' => $ip]);
        self::assertSame([409, 'IP_ADDRESS_ALREADY_EXISTS'], $this->detalle('POST', "/api/v1/network/assets/{$this->asset($this->site)}/interfaces",
            ['kind' => 'ETHERNET', 'ip_mode' => 'STATIC', 'ip' => $ip], $this->admin));
        // The last word is the database's, also for two requests at once.
        foreach ([['NIC_MAC' => $mac, 'NIC_IP_MODE' => 'DHCP'], ['NIC_IP' => $ip, 'NIC_IP_MODE' => 'STATIC']] as $i => $row) {
            try {
                D::conexion()->insert('NET_INTERFACE', ['NIC_ACT_ASSET' => Ident::aHex($this->asset($this->site)), 'NIC_KIND' => 'OTHER', ...$row]);
                self::fail('Oracle let a repeated address in.');
            } catch (UniqueConstraintViolationException $e) {
                self::assertSame(['MAC_ADDRESS_ALREADY_EXISTS', 'IP_ADDRESS_ALREADY_EXISTS'][$i], Unicidad::codigo($e));
            }
        }
        // It is found by its address or by part of its MAC, in any spelling, and it stays in its history.
        $found = $this->ok(200, 'GET', '/api/v1/network/interfaces?q='.substr(str_replace(':', '', $mac), 0, 10), token: $this->technician);
        self::assertSame([1, $asset], [$found['total'], $found['items'][0]['asset_id']]);
        // The asset list finds it by its MAC and by its address too.
        foreach ([$mac, $ip] as $typed) {
            $assets = $this->ok(200, 'POST', '/api/v1/core/activos/search', ['q' => $typed, 'page' => 1, 'per_page' => 10], $this->technician);
            self::assertSame([$asset], array_column($assets['items'], 'ACT_Activo'), $typed);
        }
        $kardex = D::contar('SELECT COUNT(*) FROM "INV_KARDEX" WHERE "ACT_Activo" = :a AND "KDX_Motivo" = \'Interfaz de red\'', ['a' => Ident::aHex($asset)]);
        self::assertSame(2, $kardex);
    }

    public function testMovingTheDeviceFreesItsAddressAndDecommissioningItFreesItsMac(): void
    {
        [$asset, $mac, $ip] = [$this->asset($this->site), self::mac(), self::ip()];
        $this->add($asset, ['kind' => 'ETHERNET', 'mac' => $mac, 'ip_mode' => 'RESERVED', 'ip' => $ip]);
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "SED_Sede" = :s WHERE "ACT_Activo" = :a', ['s' => $this->otherSite, 'a' => Ident::aHex($asset)]);
        [$moved] = $this->ok(200, 'GET', "/api/v1/network/assets/{$asset}/interfaces", token: $this->admin);
        self::assertSame(['DHCP', null, $ip, $this->otherSite], [$moved['ip_mode'], $moved['ip'], $moved['previous_ip'], $moved['site_id']]);
        // The technician of the first site no longer sees it.
        self::assertSame(404, $this->pedir('PATCH', "/api/v1/network/interfaces/{$moved['id']}", ['kind' => 'ETHERNET', 'mac' => $mac, 'ip_mode' => 'DHCP'], $this->technician)[0]);
        $edited = $this->ok(200, 'PATCH', "/api/v1/network/interfaces/{$moved['id']}", ['kind' => 'ETHERNET', 'mac' => $mac, 'ip_mode' => 'STATIC', 'ip' => $ip], $this->admin);
        self::assertNull($edited['previous_ip']);

        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Baja_Fecha" = SYSDATE WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($asset)]);
        $this->add($this->asset($this->otherSite), ['kind' => 'ETHERNET', 'mac' => $mac, 'ip_mode' => 'RESERVED', 'ip' => $ip]);
        self::assertSame([409, 'ASSET_DECOMMISSIONED'], $this->detalle('POST', "/api/v1/network/assets/{$asset}/interfaces", ['kind' => 'WIFI', 'mac' => self::mac(), 'ip_mode' => 'DHCP'], $this->admin));
        $this->ok(204, 'DELETE', "/api/v1/network/interfaces/{$moved['id']}", token: $this->admin);
    }

    public function testAnAddressOutsideTheRangesOfItsSiteIsSavedAndFlagged(): void
    {
        $asset = $this->asset($this->site);
        $range = $this->ok(201, 'POST', '/api/v1/network/ranges', ['site_id' => $this->site, 'name' => 'Oficinas', 'cidr' => '10.20.30.7/24', 'vlan' => 30], $this->admin);
        self::assertSame('10.20.30.0/24', $range['cidr']);
        self::assertSame([409, 'NETWORK_RANGE_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/network/ranges',
            ['site_id' => $this->site, 'name' => 'Otra vez', 'cidr' => '10.20.30.0/24'], $this->admin));
        self::assertSame([422, 'INVALID_NETWORK_RANGE'], $this->detalle('POST', '/api/v1/network/ranges', ['site_id' => $this->site, 'name' => 'X', 'cidr' => '10.20.30.0'], $this->admin));
        self::assertSame(403, $this->pedir('POST', '/api/v1/network/ranges', ['site_id' => $this->site, 'name' => 'X', 'cidr' => '10.1.0.0/16'], $this->technician)[0]);

        self::assertFalse($this->add($asset, ['kind' => 'ETHERNET', 'ip_mode' => 'STATIC', 'ip' => '10.20.30.40'])['out_of_range']);
        self::assertTrue($this->add($asset, ['kind' => 'OTHER', 'ip_mode' => 'STATIC', 'ip' => '172.16.5.4'])['out_of_range']);
        // Corregir solo el nombre o la VLAN (el mismo rango): no choca consigo mismo.
        // Con lo que manda la pantalla: la versión que cargó y una clave de idempotencia.
        [$estado, $mismo] = $this->pedir('PATCH', "/api/v1/network/ranges/{$range['id']}", ['name' => 'Oficinas piso 2', 'cidr' => '10.20.30.0/24', 'vlan' => 31],
            $this->admin, ['If-Match' => '"1"', 'Idempotency-Key' => bin2hex(random_bytes(16)), 'X-Client-Id' => 'b1e6c0de-0000-4000-8000-000000000001']);
        self::assertSame(200, $estado, (string) json_encode($mismo));
        self::assertSame(['Oficinas piso 2', '10.20.30.0/24', 31], [$mismo['name'], $mismo['cidr'], $mismo['vlan']]);
        $this->ok(200, 'PATCH', "/api/v1/network/ranges/{$range['id']}", ['name' => 'Todo', 'cidr' => '172.16.0.0/16'], $this->admin);
        $flags = array_column($this->ok(200, 'GET', "/api/v1/network/assets/{$asset}/interfaces", token: $this->admin), 'out_of_range', 'ip');
        self::assertSame(['10.20.30.40' => true, '172.16.5.4' => false], $flags);
        $this->ok(204, 'DELETE', "/api/v1/network/ranges/{$range['id']}", token: $this->admin);
    }

    public function testAnExtensionBelongsToItsAreaAndOutlivesThePhone(): void
    {
        $number = (string) random_int(1000, 999999);
        $area = I::area($this->site);
        [$phone, $newPhone] = [$this->asset($this->site), $this->asset($this->site)];
        $extension = $this->ok(201, 'POST', '/api/v1/extensions', ['site_id' => $this->site, 'number' => $number, 'area_id' => $area, 'position' => 'Recepción', 'asset_id' => $phone], $this->technician);
        self::assertSame([$number, 'Recepción', $phone, true], [$extension['number'], $extension['position'], $extension['asset_id'], $extension['active']]);

        $body = ['site_id' => $this->site, 'number' => $number, 'position' => 'Otro'];
        self::assertSame([409, 'EXTENSION_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/extensions', $body, $this->admin));
        $this->ok(201, 'POST', '/api/v1/extensions', ['site_id' => $this->otherSite, ...array_diff_key($body, ['site_id' => 1])], $this->admin);
        self::assertSame([422, 'EXTENSION_NEEDS_AREA_OR_POSITION'], $this->detalle('POST', '/api/v1/extensions', ['site_id' => $this->site, 'number' => '77'], $this->admin));
        self::assertSame([422, 'EXTENSION_AREA_OF_ANOTHER_SITE'], $this->detalle('POST', '/api/v1/extensions', ['site_id' => $this->otherSite, 'number' => '78', 'area_id' => $area], $this->admin));
        self::assertSame([422, 'EXTENSION_DEVICE_OF_ANOTHER_SITE'], $this->detalle('POST', '/api/v1/extensions',
            ['site_id' => $this->otherSite, 'number' => '79', 'position' => 'X', 'asset_id' => $phone], $this->admin));
        self::assertSame(422, $this->pedir('POST', '/api/v1/extensions', ['site_id' => $this->site, 'number' => '12-A', 'position' => 'X'], $this->admin)[0]);

        // The phone leaves: the extension stays, without a device, and takes the new one.
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Baja_Fecha" = SYSDATE WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($phone)]);
        $edit = ['number' => $number, 'area_id' => $area, 'position' => 'Recepción', 'asset_id' => $newPhone];
        self::assertSame($newPhone, $this->ok(200, 'PATCH', "/api/v1/extensions/{$extension['id']}", $edit, $this->technician)['asset_id']);
        self::assertCount(1, $this->ok(200, 'GET', "/api/v1/extensions?asset_id={$newPhone}", token: $this->technician));
        $this->ok(200, 'PATCH', "/api/v1/extensions/{$extension['id']}", ['active' => false], $this->admin);
        $history = $this->ok(200, 'GET', "/api/v1/extensions/{$extension['id']}/history", token: $this->admin);
        self::assertSame(['DEACTIVATED', 'DEVICE_LINKED', 'DEVICE_RELEASED', 'CREATED'], array_column($history, 'type'));
        self::assertNotNull($history[0]['user']);

        // Its number is free again, so it cannot come back while another one uses it.
        $this->ok(201, 'POST', '/api/v1/extensions', $body, $this->admin);
        self::assertSame([409, 'EXTENSION_ALREADY_EXISTS'], $this->detalle('PATCH', "/api/v1/extensions/{$extension['id']}", ['active' => true], $this->admin));
    }

    public function testPurchasingUsesTheDirectoryWithoutSeeingTheInventory(): void
    {
        $this->ok(201, 'POST', '/api/v1/extensions', ['site_id' => $this->site, 'number' => '4321', 'position' => 'Caja', 'asset_id' => $this->asset($this->site)], $this->admin);
        $buyer = $this->tokenDe(D::crearUsuario(['rol' => 'COMPRAS', 'sedes' => [$this->site]]));
        [$seen] = $this->ok(200, 'GET', '/api/v1/extensions', token: $buyer);
        self::assertSame(['4321', null, null], [$seen['number'], $seen['asset_id'], $seen['asset_code']]);
        self::assertSame(403, $this->pedir('POST', '/api/v1/extensions', ['site_id' => $this->site, 'number' => '4322', 'position' => 'X'], $buyer)[0]);
        self::assertSame(403, $this->pedir('GET', '/api/v1/network/interfaces', null, $buyer)[0]);
        // Another site's directory is not listed.
        $outsider = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$this->otherSite]]));
        self::assertSame([], $this->ok(200, 'GET', '/api/v1/extensions', token: $outsider));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function add(string $asset, array $body, ?string $token = null): array
    {
        return $this->ok(201, 'POST', "/api/v1/network/assets/{$asset}/interfaces", $body, $token ?? $this->admin);
    }

    private function asset(int $site): string
    {
        return $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Codigo_Interno' => 'RED'.D::sufijo(), 'ACT_Serie_Fabricante' => 'SN'.D::sufijo(),
            'TAC_Tipo_Activo' => $this->type, 'MOD_Modelo' => $this->model, 'EOP_Estado_Operativo' => I::estado('Disponible'), 'SED_Sede' => $site,
            'ACT_Fecha_Compra' => '2026-01-15', 'ACT_Costo' => 100], $this->admin)['ACT_Activo'];
    }

    private static function mac(): string
    {
        return implode(':', str_split('02'.strtoupper(bin2hex(random_bytes(5))), 2));
    }

    private static function ip(): string
    {
        return '10.'.random_int(0, 255).'.'.random_int(0, 255).'.'.random_int(1, 254);
    }
}

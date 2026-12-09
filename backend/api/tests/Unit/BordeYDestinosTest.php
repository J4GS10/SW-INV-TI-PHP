<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Http\ClienteHttp;
use App\Integracion\DestinoPermitido;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** IP real del cliente solo a través de un proxy de confianza, y servidores de integración que no apuntan al sistema. */
final class BordeYDestinosTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('PROXIES_CONFIABLES=10.9.0.2,192.168.50.0/24');
        $this->olvidarProxies();
    }

    protected function tearDown(): void
    {
        putenv('PROXIES_CONFIABLES');
        $this->olvidarProxies();
    }

    public function testDetrasDelProxyDeConfianzaCuentaLaIpQueEsteInforma(): void
    {
        self::assertSame('203.0.113.7', ClienteHttp::ip($this->pedido('10.9.0.2', ['HTTP_X_REAL_IP' => '203.0.113.7'])));
        self::assertSame('198.51.100.4', ClienteHttp::ip($this->pedido('192.168.50.9', ['HTTP_X_FORWARDED_FOR' => '1.1.1.1, 198.51.100.4'])),
            'Del encadenado vale el último salto: el que agregó el proxy.');
        self::assertSame('10.9.0.2', ClienteHttp::ip($this->pedido('10.9.0.2')));
    }

    public function testDesdeCualquierOtroOrigenLosEncabezadosNoCuentan(): void
    {
        $falso = ['HTTP_X_REAL_IP' => '8.8.8.8', 'HTTP_X_FORWARDED_FOR' => '8.8.4.4'];
        self::assertSame('172.18.0.33', ClienteHttp::ip($this->pedido('172.18.0.33', $falso)),
            'Otro contenedor de la red no puede falsear la IP de la auditoría ni de los límites.');
    }

    public function testLosServiciosInternosYLocalhostNoSonDestinosValidos(): void
    {
        foreach (['localhost', 'oracle', 'ldap://redis:389', 'smtp://mercure:25', '127.0.0.1', '[::1]:389', '169.254.169.254', 'app.localhost'] as $valor) {
            self::assertNotNull(DestinoPermitido::prohibido($valor), $valor);
        }
        self::assertSame('minio', DestinoPermitido::prohibido('ldaps://dc1.empresa.test:636 ldap://minio:389'),
            'Basta un servidor interno en la lista para rechazarla.');
    }

    public function testUnContenedorDeLaRedInternaNoEsDestinoAunqueSeEscribaSuIp(): void
    {
        // /proc/net/route de un contenedor: su red del compose (172.18.0.0/16) y la salida por la puerta de enlace.
        $tabla = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT\n"
            ."eth0\t00000000\t010012AC\t0003\t0\t0\t0\t00000000\t0\t0\t0\n"
            ."eth0\t000012AC\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n";
        self::assertSame(['172.18.0.0/16'], DestinoPermitido::redesDeRuta($tabla), 'La ruta por defecto no cuenta: por ahí están los de la empresa.');
        self::assertSame('172.18.0.7', DestinoPermitido::prohibido('smtp://172.18.0.7:25', ['172.18.0.0/16']));
        self::assertNull(DestinoPermitido::prohibido('10.20.30.40', ['172.18.0.0/16']), 'Un servidor de la empresa se alcanza por la puerta de enlace.');
    }

    public function testLosDoblesDeLasPruebasSePuedenEximirPorNombre(): void
    {
        putenv('DESTINOS_INTERNOS_PERMITIDOS=mailpit, samba-ad-pruebas');
        try {
            self::assertNull(DestinoPermitido::prohibido('mailpit', ['127.0.0.0/8']));
            self::assertSame('oracle', DestinoPermitido::prohibido('ldap://samba-ad-pruebas ldap://oracle', []));
        } finally {
            putenv('DESTINOS_INTERNOS_PERMITIDOS');
        }
    }

    public function testLosServidoresDeLaEmpresaSiSonValidos(): void
    {
        self::assertNull(DestinoPermitido::prohibido('203.0.113.25', []));
        self::assertNull(DestinoPermitido::prohibido('ldaps://198.51.100.10:636, ldap://198.51.100.11', []));
        self::assertSame(['dc1.empresa.test', 'fe80::1', 'smtp.empresa.test'],
            DestinoPermitido::hosts('ldaps://DC1.empresa.test:636 [fe80::1]:389; smtp.empresa.test:587'));
    }

    /** @param array<string, string> $server */
    private function pedido(string $remoto, array $server = []): Request
    {
        return Request::create('/api/v1/me', server: ['REMOTE_ADDR' => $remoto, ...$server]);
    }

    private function olvidarProxies(): void
    {
        $clase = new \ReflectionClass(ClienteHttp::class);
        $clase->setStaticPropertyValue('confiables', null);
        $clase->setStaticPropertyValue('resueltoEn', 0);
    }
}

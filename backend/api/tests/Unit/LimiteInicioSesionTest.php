<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Config\Ajustes;
use App\EventListener\LimiteListener;
use App\Http\ErrorApi;
use App\Http\Limite;
use App\Http\Limitador;
use App\Seguridad\Tokens;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * El inicio de sesión cuenta los intentos por cuenta e IP, con un techo aparte por IP: los fallos contra
 * una cuenta se frenan sin que el resto de la oficina (misma IP pública o NAT) pierda el acceso, y quien
 * prueba muchas cuentas desde un mismo origen choca con el techo.
 */
final class LimiteInicioSesionTest extends TestCase
{
    private string $directorio;
    private LimiteListener $listener;
    private Tokens $tokens;

    protected function setUp(): void
    {
        $this->directorio = sys_get_temp_dir().'/limite_login_'.bin2hex(random_bytes(4));
        $ajustes = Ajustes::desdeEntorno([
            'SECRET_KEY' => str_repeat('k', 40),
            'RATE_LIMIT_LOGIN' => '3/minute',
            'RATE_LIMIT_LOGIN_IP' => '7/minute',
        ]);
        $this->tokens = new Tokens($ajustes);
        $this->listener = new LimiteListener(new Limitador($ajustes, $this->directorio), $this->tokens, $ajustes);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directorio);
    }

    public function testCadaCuentaTieneSuCupoYLaIpUnTecho(): void
    {
        foreach (range(1, 3) as $_) {
            self::assertTrue($this->intento('ana', '10.0.0.5'));
        }
        self::assertFalse($this->intento('ana', '10.0.0.5'), 'Cuarto intento de la misma cuenta desde la misma IP.');
        self::assertFalse($this->intento(' ANA ', '10.0.0.5'), 'La cuenta se compara sin mayúsculas ni espacios.');
        self::assertTrue($this->intento('beto', '10.0.0.5'), 'Otra cuenta de la misma oficina sigue entrando.');
        self::assertTrue($this->intento('ana', '10.0.0.9'), 'La misma cuenta desde otra IP tiene su propio cupo.');

        // Techo por IP (7): ya van 6 intentos desde 10.0.0.5; los rechazados por cuenta también cuentan.
        self::assertTrue($this->intento('carla', '10.0.0.5'));
        self::assertFalse($this->intento('dario', '10.0.0.5'), 'Muchas cuentas desde un mismo origen chocan con el techo.');
        self::assertTrue($this->intento('dario', '10.0.0.9'));
    }

    public function testElDesafio2faCuentaPorSuUsuarioYNoPorElTextoDelToken(): void
    {
        foreach (range(1, 3) as $_) {
            self::assertTrue($this->verificar($this->tokens->crearDesafio2fa('ana', null), '10.0.0.5'));
        }
        self::assertFalse($this->verificar($this->tokens->crearDesafio2fa('ana', null), '10.0.0.5'), 'Pedir un desafío nuevo no reinicia el cupo.');
        self::assertTrue($this->verificar($this->tokens->crearDesafio2fa('beto', null), '10.0.0.5'));
    }

    private function intento(string $usuario, string $ip): bool
    {
        return $this->pasa('login', Request::create('/api/v1/login/access-token', 'POST', ['username' => $usuario, 'password' => 'x']), $ip);
    }

    private function verificar(string $desafio, string $ip): bool
    {
        $request = Request::create('/api/v1/login/2fa/verify', 'POST', server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['challenge_token' => $desafio, 'code' => '000000']));

        return $this->pasa('verificar', $request, $ip);
    }

    private function pasa(string $metodo, Request $request, string $ip): bool
    {
        $request->headers->set('X-Real-IP', $ip);
        $request->attributes->set('_route', 'prueba_'.$metodo);
        try {
            /** @var callable(): mixed $controlador */
            $controlador = [new RutasDePrueba(), $metodo];
            ($this->listener)(new ControllerEvent($this->createStub(HttpKernelInterface::class), $controlador, $request, HttpKernelInterface::MAIN_REQUEST));

            return true;
        } catch (ErrorApi) {
            return false;
        }
    }
}

/** Rutas con los mismos límites que LoginController. */
final class RutasDePrueba
{
    #[Limite(ajuste: 'limiteLogin', clave: Limite::CLAVE_CUENTA_E_IP, campo: 'username')]
    #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
    public function login(): void
    {
    }

    #[Limite(ajuste: 'limiteLogin', clave: Limite::CLAVE_DESAFIO_E_IP, campo: 'challenge_token')]
    #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
    public function verificar(): void
    {
    }
}

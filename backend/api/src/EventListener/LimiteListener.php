<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Config\Ajustes;
use App\Controller\SaludController;
use App\Http\ClienteHttp;
use App\Http\ErrorApi;
use App\Http\Limite;
use App\Http\Limitador;
use App\Seguridad\Tokens;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Límites de peticiones por ruta (antes de autenticar: protege a la base).
 * Cada #[Limite] de la ruta es un contador propio; sin ninguno aplica RATE_LIMIT_DEFAULT.
 * Las sondas de salud quedan fuera (balanceadores y healthchecks).
 */
#[AsEventListener(event: KernelEvents::CONTROLLER, priority: 16)]
final readonly class LimiteListener
{
    public function __construct(private Limitador $limitador, private Tokens $tokens, private Ajustes $ajustes)
    {
    }

    public function __invoke(ControllerEvent $event): void
    {
        $controlador = $event->getController();
        if (\is_array($controlador) && $controlador[0] instanceof SaludController) {
            return;
        }
        $request = $event->getRequest();
        $ruta = (string) $request->attributes->get('_route', 'sin_ruta');
        /** @var list<Limite> $limites */
        $limites = $event->getAttributes(Limite::class);
        if ([] === $limites) {
            $this->limitador->consumir($ruta, $this->ajustes->limiteDefecto, $this->claveUsuarioOIp($request));

            return;
        }
        // Todos los contadores registran el intento, aunque otro ya lo rechace: los fallos contra una cuenta
        // también cuentan para el techo de la IP.
        $rechazo = null;
        foreach ($limites as $limite) {
            $regla = null !== $limite->ajuste ? (string) $this->ajustes->{$limite->ajuste} : (string) $limite->regla;
            // El contador «usuario o IP» conserva el nombre de la ruta; los demás llevan su clave al final.
            $nombre = Limite::CLAVE_USUARIO_O_IP === $limite->clave ? $ruta : $ruta.':'.$limite->clave;
            try {
                $this->limitador->consumir($nombre, $regla, $this->clave($limite, $request));
            } catch (ErrorApi $e) {
                $rechazo ??= $e;
            }
        }
        if (null !== $rechazo) {
            throw $rechazo;
        }
    }

    private function clave(Limite $limite, Request $request): string
    {
        $campo = (string) $limite->campo;

        return match ($limite->clave) {
            Limite::CLAVE_REFRESH => $this->claveRefresh($request),
            Limite::CLAVE_CUENTA_E_IP => self::conIp('cuenta', self::cuenta($request, $campo), $request),
            Limite::CLAVE_DESAFIO_E_IP => self::conIp('desafio', $this->usuarioDelDesafio($request, $campo), $request),
            Limite::CLAVE_IP => self::ip($request),
            default => $this->claveUsuarioOIp($request),
        };
    }

    /** El usuario si trae un access token válido (firma verificada); si no, la IP real. */
    private function claveUsuarioOIp(Request $request): string
    {
        $cabecera = (string) $request->headers->get('Authorization', '');
        if (1 === preg_match('/^Bearer\s+(\S+)$/i', $cabecera, $m)) {
            $payload = $this->tokens->payloadValido($m[1], 'access');
            if (null !== $payload) {
                return 'user:'.$payload['sub'];
            }
        }

        return self::ip($request);
    }

    /**
     * /login/refresh: el usuario de la cookie de refresh (firma válida). Contar por
     * IP haría que una oficina tras un NAT compartiera el cupo y perdiera la sesión.
     */
    private function claveRefresh(Request $request): string
    {
        $token = $request->cookies->get(\App\Http\CookiesSesion::REFRESH);
        if (\is_string($token) && '' !== $token) {
            $payload = $this->tokens->payloadValido($token, 'refresh');
            if (null !== $payload) {
                return 'refresh:'.$payload['sub'];
            }
        }

        return self::ip($request);
    }

    /** El sujeto del desafío 2FA si su firma es válida; un token falso cuenta solo por IP. */
    private function usuarioDelDesafio(Request $request, string $campo): ?string
    {
        $token = self::campo($request, $campo);
        $payload = null === $token ? null : $this->tokens->decodificarDesafio($token);

        return null === $payload ? null : (string) $payload['sub'];
    }

    /**
     * Cuenta e IP en una sola clave. La cuenta va resumida (hash): las claves de la caché no admiten
     * cualquier carácter y el nombre de usuario no queda escrito en los contadores. Sin cuenta en la
     * petición cuenta solo la IP (esa petición la rechazará la validación).
     */
    private static function conIp(string $tipo, ?string $cuenta, Request $request): string
    {
        $ip = self::ip($request);

        return null === $cuenta ? $ip : $tipo.':'.hash('sha256', $cuenta).'|'.$ip;
    }

    /** Usuario o correo de la petición, sin mayúsculas ni espacios en los extremos. */
    private static function cuenta(Request $request, string $campo): ?string
    {
        $valor = self::campo($request, $campo);
        $texto = null === $valor ? '' : mb_strtolower(trim($valor));

        return '' === $texto ? null : $texto;
    }

    /** Un campo de texto del formulario (OAuth2) o del cuerpo JSON, tal como llegó. */
    private static function campo(Request $request, string $campo): ?string
    {
        $valor = $request->request->get($campo);
        if (null === $valor && str_contains((string) $request->headers->get('Content-Type', ''), 'json')) {
            try {
                $json = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
                $valor = \is_array($json) ? ($json[$campo] ?? null) : null;
            } catch (\JsonException) {
                $valor = null;
            }
        }

        return \is_string($valor) && '' !== $valor ? $valor : null;
    }

    private static function ip(Request $request): string
    {
        return ClienteHttp::ip($request) ?? 'desconocida';
    }
}

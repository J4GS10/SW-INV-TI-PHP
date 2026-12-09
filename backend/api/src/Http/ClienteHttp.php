<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/** Datos del cliente para auditoría y límites (misma política que el backend anterior). */
final class ClienteHttp
{
    /** Proxies de confianza resueltos a IP, y cuándo se resolvieron (los contenedores cambian de IP al recrearse). */
    /** @var list<string>|null */
    private static ?array $confiables = null;
    private static int $resueltoEn = 0;

    /**
     * IP real: X-Real-IP (la fija el proxy con la IP del peer) > ÚLTIMO valor de
     * X-Forwarded-For (el que añadió el proxy más cercano; el primero lo puede
     * inyectar el cliente) > IP del socket.
     *
     * Los encabezados solo cuentan si la conexión viene de un proxy de confianza (Caddy, o el propio contenedor
     * por 127.0.0.1): cualquier otro contenedor de la red podría escribirlos y falsear la IP de la auditoría y
     * de los límites de inicio de sesión. PROXIES_CONFIABLES: nombres, IP o rangos separados por coma.
     */
    public static function ip(Request $request): ?string
    {
        $socket = $request->server->get('REMOTE_ADDR');
        $socket = \is_string($socket) && '' !== $socket ? $socket : null;
        if (null === $socket || !self::desdeProxyConfiable($socket)) {
            return $socket;
        }
        $real = trim((string) $request->headers->get('x-real-ip', ''));
        if ('' !== $real) {
            return $real;
        }
        $saltos = array_values(array_filter(array_map('trim', explode(',', (string) $request->headers->get('x-forwarded-for', '')))));
        if ([] !== $saltos) {
            return $saltos[\count($saltos) - 1];
        }

        return $socket;
    }

    private static function desdeProxyConfiable(string $ip): bool
    {
        // Se vuelve a resolver si la IP no está y la lista tiene más de 30 s: Caddy recreado cambia de IP.
        if (null === self::$confiables || (!IpUtils::checkIp($ip, self::$confiables) && time() - self::$resueltoEn > 30)) {
            self::$confiables = self::resolver();
            self::$resueltoEn = time();
        }

        return IpUtils::checkIp($ip, self::$confiables);
    }

    /** @return list<string> */
    private static function resolver(): array
    {
        $config = getenv('PROXIES_CONFIABLES');
        $lista = [];
        foreach (explode(',', false === $config || '' === trim($config) ? 'caddy,127.0.0.1,::1' : $config) as $entrada) {
            $entrada = trim($entrada);
            if ('' === $entrada) {
                continue;
            }
            if (false !== filter_var(explode('/', $entrada)[0], \FILTER_VALIDATE_IP)) {
                $lista[] = $entrada;
            } else {
                array_push($lista, ...(gethostbynamel($entrada) ?: []));
            }
        }

        return $lista;
    }

    public static function userAgent(Request $request): ?string
    {
        $ua = $request->headers->get('user-agent');

        return null === $ua || '' === $ua ? null : mb_substr($ua, 0, 255);
    }

    /** Desde dónde llega la petición, para la bitácora. */
    public static function origen(Request $request): \App\Dominio\Origen
    {
        return new \App\Dominio\Origen(self::ip($request), self::userAgent($request));
    }
}

<?php

declare(strict_types=1);

namespace App\Integracion;

/**
 * Hacia dónde puede conectarse la API para el correo (SMTP) y el directorio (LDAP).
 *
 * La API está en la red interna del sistema, junto a Oracle, Redis y MinIO. Sin este filtro, las pruebas de
 * conexión de *Integración* (y la configuración guardada) servirían para sondear esos servicios o el propio
 * contenedor. Se rechazan los servicios del sistema (por nombre y por estar en una red interna del contenedor),
 * localhost, loopback y enlace local. Las IP privadas de la empresa (10.x, 192.168.x…) sí se permiten: ahí viven el servidor de
 * correo y los controladores de dominio.
 */
final class DestinoPermitido
{
    /** Servicios del compose (deploy/docker-compose.yml). */
    private const array SERVICIOS = ['oracle', 'redis', 'minio', 'minio_init', 'mercure', 'caddy', 'frontend', 'api_php', 'worker_php',
        'migrador', 'backup_db', 'backup_minio', 'backup_replica', 'ha_agente'];

    private const array RANGOS_PROHIBIDOS = ['127.0.0.0/8', '::1/128', '0.0.0.0/8', '169.254.0.0/16', 'fe80::/10', '::/128'];

    /**
     * Hosts de un valor de servidor: «smtp.empresa.com», «ldaps://dc1:636 ldap://dc2», «[fe80::1]:389»…
     *
     * @return list<string>
     */
    public static function hosts(string $valor): array
    {
        $hosts = [];
        foreach (preg_split('/[\s,;]+/', trim($valor)) ?: [] as $parte) {
            if ('' === $parte) {
                continue;
            }
            $host = str_contains($parte, '://') ? parse_url($parte, \PHP_URL_HOST) : preg_replace('/:\d+$/', '', $parte);
            $host = trim((string) $host, '[]');
            if ('' !== $host) {
                $hosts[] = strtolower($host);
            }
        }

        return $hosts;
    }

    /**
     * Primer host no permitido del valor, o null si todos lo están.
     *
     * Sin consultas DNS de más: solo se resuelve el host indicado (hace falta para conectarse igual). Lo interno
     * se reconoce por las redes a las que el contenedor está conectado directamente (/proc/net/route): ahí solo
     * hay contenedores del sistema; los servidores de la empresa se alcanzan por la puerta de enlace.
     * DESTINOS_INTERNOS_PERMITIDOS (nombres separados por coma) exime a los dobles de las pruebas (Mailpit, Samba AD).
     *
     * @param list<string>|null $redesLocales redes conectadas (CIDR); null = las del contenedor
     */
    public static function prohibido(string $valor, ?array $redesLocales = null): ?string
    {
        $config = getenv('DESTINOS_INTERNOS_PERMITIDOS');
        if (false === $config) {
            $config = $_SERVER['DESTINOS_INTERNOS_PERMITIDOS'] ?? $_ENV['DESTINOS_INTERNOS_PERMITIDOS'] ?? '';
        }
        $permitidos = array_filter(array_map(static fn (string $h): string => strtolower(trim($h)), explode(',', (string) $config)));
        foreach (self::hosts($valor) as $host) {
            if (\in_array($host, $permitidos, true)) {
                continue;
            }
            if ('localhost' === $host || str_ends_with($host, '.localhost') || \in_array($host, self::SERVICIOS, true)) {
                return $host;
            }
            $ips = false !== filter_var($host, \FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
            $redesLocales ??= self::redesDeRuta((string) @file_get_contents('/proc/net/route'));
            foreach ($ips as $ip) {
                if (self::enRangos($ip, self::RANGOS_PROHIBIDOS) || self::enRangos($ip, $redesLocales)) {
                    return $host;
                }
            }
        }

        return null;
    }

    /**
     * Redes conectadas directamente (sin puerta de enlace) según el formato de /proc/net/route, en CIDR.
     *
     * @return list<string>
     */
    public static function redesDeRuta(string $tabla): array
    {
        $redes = [];
        foreach (\array_slice(preg_split('/\R/', trim($tabla)) ?: [], 1) as $linea) {
            $c = preg_split('/\s+/', trim($linea)) ?: [];
            // Iface Destination Gateway Flags RefCnt Use Metric Mask …: destino y máscara en hexadecimal, bytes al revés.
            if (\count($c) < 8 || '00000000' !== $c[2] || '00000000' === $c[1]
                || 1 !== preg_match('/^[0-9A-Fa-f]{8}$/', $c[1]) || 1 !== preg_match('/^[0-9A-Fa-f]{8}$/', $c[7])) {
                continue;
            }
            $ip = implode('.', array_reverse(array_map('hexdec', str_split($c[1], 2))));
            $bits = substr_count(decbin((int) hexdec($c[7])), '1');
            $redes[] = "{$ip}/{$bits}";
        }

        return array_values(array_unique($redes));
    }

    /**
     * Si la IP cae en alguno de los rangos CIDR (IPv4 o IPv6). Propio, para no depender de la capa HTTP.
     *
     * @param list<string> $rangos
     */
    private static function enRangos(string $ip, array $rangos): bool
    {
        $binaria = @inet_pton($ip);
        if (false === $binaria) {
            return false;
        }
        foreach ($rangos as $rango) {
            $partes = explode('/', $rango);
            $red = $partes[0];
            $bits = $partes[1] ?? null;
            $base = @inet_pton($red);
            if (false === $base || \strlen($base) !== \strlen($binaria)) {
                continue;
            }
            $bits = null === $bits ? 8 * \strlen($base) : (int) $bits;
            $bytes = intdiv($bits, 8);
            if (substr($binaria, 0, $bytes) !== substr($base, 0, $bytes)) {
                continue;
            }
            $resto = $bits % 8;
            $mascara = (0xFF << (8 - $resto)) & 0xFF;
            if (0 === $resto || (\ord($binaria[$bytes]) & $mascara) === (\ord($base[$bytes]) & $mascara)) {
                return true;
            }
        }

        return false;
    }

}

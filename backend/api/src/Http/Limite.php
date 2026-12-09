<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Límite de peticiones de una ruta (sustituye al global RATE_LIMIT_DEFAULT). Se puede repetir:
 * cada atributo es un contador propio y la petición debe caber en todos.
 *
 *   #[Limite('5/minute')]                      regla fija
 *   #[Limite(ajuste: 'limiteLogin')]           regla tomada de App\Config\Ajustes
 *   #[Limite(ajuste: 'limiteRefresh', clave: Limite::CLAVE_REFRESH)]
 *   #[Limite(ajuste: 'limiteLogin', clave: Limite::CLAVE_CUENTA_E_IP, campo: 'username')]
 *   #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
 *
 * Claves:
 *  - CLAVE_USUARIO_O_IP (por defecto): el usuario si la petición trae un access token válido; si no, la IP.
 *  - CLAVE_REFRESH: el usuario de la cookie de refresh.
 *  - CLAVE_CUENTA_E_IP: la cuenta que nombra la petición (`campo` del formulario o del JSON) junto con la
 *    IP. Así los intentos contra una cuenta se frenan sin que una oficina tras un NAT comparta el cupo.
 *  - CLAVE_DESAFIO_E_IP: el usuario del desafío 2FA (`campo`, token firmado) junto con la IP.
 *  - CLAVE_IP: solo la IP; techo para quien prueba muchas cuentas desde el mismo origen.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class Limite
{
    public const string CLAVE_USUARIO_O_IP = 'usuario_o_ip';
    public const string CLAVE_REFRESH = 'refresh';
    public const string CLAVE_CUENTA_E_IP = 'cuenta_e_ip';
    public const string CLAVE_DESAFIO_E_IP = 'desafio_e_ip';
    public const string CLAVE_IP = 'ip';

    public function __construct(
        public ?string $regla = null,
        public ?string $ajuste = null,
        public string $clave = self::CLAVE_USUARIO_O_IP,
        public ?string $campo = null,
    ) {
        if (\in_array($clave, [self::CLAVE_CUENTA_E_IP, self::CLAVE_DESAFIO_E_IP], true) && null === $campo) {
            throw new \InvalidArgumentException("La clave {$clave} necesita el campo de la petición que la identifica.");
        }
    }
}

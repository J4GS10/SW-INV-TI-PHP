<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\Peticion;
use App\Autenticacion\AccesoCuenta;
use App\Autenticacion\AutoservicioContrasena;
use App\Autenticacion\CierreDeSesion;
use App\Autenticacion\Domain\DesafioSegundoFactor;
use App\Autenticacion\Domain\SesionAbierta;
use App\Crud\Campo;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Organizacion\AccountMailbox;
use App\Repositorio\UsuarioRepositorio;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\CookiesSesion;
use App\Http\ErrorApi;
use App\Validacion\ErrorValidacion;
use App\Http\Limite;
use App\ProfilePhoto\Domain\ProfilePhoto;
use App\ProfilePhoto\Infrastructure\ProfilePhotoRepository;
use App\Repositorio\SesionRepositorio;
use App\Seguridad\Autenticado;
use App\Seguridad\CodigosOperador;
use App\Seguridad\SessionKeyProof;
use App\Seguridad\Tokens;
use App\Seguridad\UsuarioActual;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Autenticación y autoservicio de la cuenta. Contrato idéntico al backend
 * actual (rutas, códigos HTTP y cuerpos).
 */
#[Route('/api/v1')]
final readonly class LoginController
{
    private const string MENSAJE_RESET = 'Si la cuenta existe, se enviaron instrucciones al correo registrado.';

    public function __construct(
        private AccesoCuenta $acceso,
        private CierreDeSesion $cierreDeSesion,
        private AutoservicioContrasena $contrasenas,
        private CookiesSesion $cookies,
        private SesionRepositorio $sesiones,
        private ProfilePhotoRepository $fotos,
        private CodigosOperador $codigosOperador,
        private UsuarioRepositorio $usuarios,
        private AccountMailbox $mailbox,
        private Tokens $tokens,
    ) {
    }

    /** Login compatible con OAuth2 (formulario username/password), con bloqueo progresivo y auditoría. */
    #[Route('/login/access-token', methods: ['POST'])]
    #[Limite(ajuste: 'limiteLogin', clave: Limite::CLAVE_CUENTA_E_IP, campo: 'username')]
    #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
    public function accessToken(Request $request): Response
    {
        $form = $request->request->all();
        ErrorValidacion::exigirCampos($form, 'username', 'password');
        if (isset($form['grant_type']) && 'password' !== $form['grant_type']) {
            throw new ErrorValidacion([[
                'type' => 'string_pattern_mismatch', 'loc' => ['body', 'grant_type'],
                'msg' => "String should match pattern '^password$'", 'input' => $form['grant_type'],
            ]]);
        }
        $resultado = $this->acceso->conContrasena((string) $form['username'], (string) $form['password'], CookiesSesion::equipo($request),
            ClienteHttp::ip($request), ClienteHttp::userAgent($request), self::prueba($request));
        if ($resultado instanceof DesafioSegundoFactor) {
            return CookiesSesion::sinCache(new JsonResponse([
                'requires_2fa' => true,
                'method' => $resultado->metodo,
                'challenge_token' => $resultado->token,
                // Días que se puede recordar este equipo al ingresar el código (0 = no se ofrece).
                'remember_days' => $resultado->diasRecordar,
            ]));
        }

        return $this->conSesion($resultado);
    }

    /**
     * Segundo paso del login con 2FA: código TOTP o de correo, o un código de
     * recuperación, contra el desafío emitido tras la contraseña.
     */
    #[Route('/login/2fa/verify', methods: ['POST'])]
    #[Limite(ajuste: 'limiteLogin', clave: Limite::CLAVE_DESAFIO_E_IP, campo: 'challenge_token')]
    #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
    public function verificar2fa(Request $request): Response
    {
        $entrada = Peticion::json($request);
        $desafioToken = $entrada->texto('challenge_token', min: 10);
        $codigo = $entrada->texto('code', min: 4, max: 20);
        $recordar = true === $entrada->logico('remember_device');
        $entrada->validar();

        return $this->conSesion($this->acceso->conSegundoFactor((string) $desafioToken, (string) $codigo, $recordar,
            ClienteHttp::ip($request), ClienteHttp::userAgent($request), self::prueba($request)));
    }

    /**
     * Nuevo access token a partir del refresh (cuerpo o cookie HttpOnly), ROTANDO
     * el refresh de forma atómica. Reusar un refresh ya rotado fuera del margen
     * de gracia indica robo: se revocan todas las sesiones del usuario.
     */
    #[Route('/login/refresh', methods: ['POST'])]
    #[Limite(ajuste: 'limiteRefresh', clave: Limite::CLAVE_REFRESH)]
    public function refresh(Request $request): Response
    {
        $entrada = Peticion::json($request);
        $delCuerpo = $entrada->texto('refresh_token', opcional: true);
        $entrada->validar();

        $refresh = $delCuerpo ?: CookiesSesion::refresh($request);
        try {
            return $this->conSesion($this->acceso->renovar($refresh, ClienteHttp::ip($request), ClienteHttp::userAgent($request), self::prueba($request)));
        } catch (ErrorDominio $error) {
            if ('USE_DPOP_NONCE' !== $error->detalle) {
                throw $error;
            }
            // El navegador tiene la llave pero no sabía qué firmar (recargó la página): se le dice y repite.
            throw new ErrorApi(401, $error->detalle, [SessionKeyProof::NONCE_HEADER => $this->nonce($refresh)]);
        }
    }

    private static function prueba(Request $request): ?SessionKeyProof
    {
        return SessionKeyProof::verify($request->headers->get(SessionKeyProof::HEADER), $request->getMethod(), $request->getPathInfo());
    }

    private function nonce(string $refresh): string
    {
        return $this->tokens->nonceDeRenovacion((string) Tokens::jtiSinVerificar($refresh));
    }

    /**
     * Cierra la sesión actual: revoca el refresh (cuerpo o cookie) y el access del
     * header, y borra la cookie. No exige un access vigente (el cierre por
     * inactividad ocurre con el access ya expirado): cada token se valida por
     * firma antes de revocarlo. Idempotente: siempre 204.
     */
    #[Route('/login/logout', methods: ['POST'])]
    #[Limite('20/minute')]
    public function logout(Request $request): Response
    {
        [$ip, $ua] = [ClienteHttp::ip($request), ClienteHttp::userAgent($request)];
        $entrada = Peticion::json($request);
        $delCuerpo = $entrada->texto('refresh_token', opcional: true);
        $entrada->validar();

        $candidatos = [];
        $refresh = $delCuerpo ?: CookiesSesion::refresh($request);
        if ('' !== $refresh) {
            $candidatos[] = [$refresh, 'refresh'];
        }
        if (1 === preg_match('/^Bearer\s+(\S+)$/i', (string) $request->headers->get('Authorization', ''), $m)) {
            $candidatos[] = [$m[1], 'access'];
        }

        $this->cierreDeSesion->actual($candidatos, $ip, $ua);

        $respuesta = new Response(null, 204);
        $this->cookies->cerrar($respuesta);

        return $respuesta;
    }

    /** Cierra TODAS las sesiones del usuario en todos los dispositivos. */
    #[Route('/login/logout-all', methods: ['POST'])]
    #[Autenticado(permitirRestringida: true)]
    #[Limite('5/minute')]
    public function logoutTodo(Request $request, UsuarioActual $actual): Response
    {
        $u = $actual->usuario();
        $this->cierreDeSesion->todas($u, ClienteHttp::ip($request), ClienteHttp::userAgent($request));
        $respuesta = new Response(null, 204);
        $this->cookies->cerrar($respuesta);

        return $respuesta;
    }

    /**
     * Inicia el restablecimiento. Responde SIEMPRE lo mismo (no revela si la
     * cuenta existe). El token de un solo uso va únicamente al correo
     * corporativo registrado, que es la prueba de que la solicitud es del dueño.
     */
    #[Route('/login/password-reset/request', methods: ['POST'])]
    #[Limite(ajuste: 'limiteLogin', clave: Limite::CLAVE_CUENTA_E_IP, campo: 'identifier')]
    #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
    public function solicitarRestablecimiento(Request $request): JsonResponse
    {
        $entrada = Peticion::json($request);
        $identificador = $entrada->texto('identifier', min: 1, max: 150);
        $entrada->validar();
        $this->contrasenas->solicitarRestablecimiento((string) $identificador, ClienteHttp::ip($request), ClienteHttp::userAgent($request));

        // Siempre la misma respuesta: no revela si la cuenta existe ni de qué tipo es.
        return new JsonResponse(['message' => self::MENSAJE_RESET], 202);
    }

    /**
     * Completa el restablecimiento: token de un solo uso y vigente, política de
     * contraseñas, y revocación de TODOS los tokens del usuario.
     */
    #[Route('/login/password-reset/confirm', methods: ['POST'])]
    #[Limite(ajuste: 'limiteLoginIp', clave: Limite::CLAVE_IP)]
    public function confirmarRestablecimiento(Request $request): Response
    {
        $entrada = Peticion::json($request);
        $token = $entrada->texto('token', min: 8, max: 200);
        $nueva = $entrada->texto('new_password', min: 1);
        $entrada->validar();
        $this->contrasenas->confirmarRestablecimiento((string) $token, (string) $nueva, ClienteHttp::ip($request), ClienteHttp::userAgent($request));

        return new Response(null, 204);
    }

    /** Información del usuario autenticado, incluido su alcance de datos. */
    #[Route('/me', methods: ['GET'])]
    #[Autenticado(permitirRestringida: true)]
    public function me(UsuarioActual $actual): JsonResponse
    {
        $u = $actual->usuario();

        return new JsonResponse([
            'username' => $u->username,
            'role' => $u->rol,
            'functions' => array_column($u->functions, 'value'),
            'active' => $u->activo,
            'person_id' => Ident::aTexto($u->personaId),
            'scope' => ['global' => $u->esGlobal(), 'sedes' => $u->sedes],
            'foto_url' => ProfilePhoto::url('/api/v1/me/foto', $this->fotos->updatedAt($u->id)),
            // Código de operador (TI y técnicos): si lo puede tener, si ya lo definió y si está bloqueado.
            'operator_code' => $this->codigosOperador->estado($u),
        ]);
    }

    /**
     * Define o cambia el código de operador propio (6 dígitos, no obvios). Con cuenta de contraseña se pide la
     * actual: un token robado no basta para fijar un código y operar en nombre de otro.
     */
    #[Route('/me/operator-code', methods: ['PUT'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[Limite('5/minute')]
    public function definirCodigoOperador(Request $request, UsuarioActual $actual): Response
    {
        $entrada = Peticion::json($request);
        $codigo = $entrada->texto('code', min: 1, max: 12);
        $contrasena = $entrada->texto('current_password', max: 128, opcional: true);
        $entrada->validar();
        $this->codigosOperador->definir($actual->usuario(), (string) $codigo, $contrasena, ClienteHttp::ip($request));

        return new Response(null, 204);
    }

    /** Sesiones activas de la cuenta (la actual marcada con `actual`). */
    #[Route('/me/sessions', methods: ['GET'])]
    #[Autenticado(permitirRestringida: true)]
    public function misSesiones(UsuarioActual $actual): JsonResponse
    {
        $sid = $actual->payload()['sid'] ?? null;

        return new JsonResponse(array_map(
            static fn (array $s): array => SesionRepositorio::serializar($s, \is_string($sid) ? $sid : null),
            $this->sesiones->activas($actual->usuario()->id),
        ));
    }

    /** Cierra una sesión propia (p. ej. un equipo perdido o no reconocido). */
    #[Route('/me/sessions/{sessionId}', methods: ['DELETE'])]
    #[Autenticado(permitirRestringida: true)]
    #[Limite('20/minute')]
    public function cerrarMiSesion(string $sessionId, Request $request, UsuarioActual $actual): Response
    {
        $this->cierreDeSesion->propia($actual->usuario(), $sessionId, ClienteHttp::ip($request), ClienteHttp::userAgent($request));

        return new Response(null, 204);
    }

    /**
     * Cambia la contraseña del usuario autenticado: re-valida la actual (un fallo
     * suma al bloqueo: un token robado no permite probar contraseñas), aplica la
     * política y el historial, y revoca TODOS sus tokens (debe volver a entrar).
     */
    #[Route('/me/password', methods: ['POST'])]
    #[Autenticado(permitirRestringida: true)]
    #[Limite('5/minute')]
    public function cambiarMiContrasena(Request $request, UsuarioActual $actual): Response
    {
        $entrada = Peticion::json($request);
        $actualPassword = $entrada->texto('current_password', min: 1);
        $nueva = $entrada->texto('new_password', min: 1);
        $entrada->validar();
        $this->contrasenas->cambiar($actual->usuario(), (string) $actualPassword, (string) $nueva, ClienteHttp::ip($request), ClienteHttp::userAgent($request));

        return new Response(null, 204);
    }

    /** Correo al que llegan los avisos y enlaces de la cuenta propia: solo el administrador del sistema, que no tiene quién se lo cambie. */
    #[Route('/me/notification-email', methods: ['GET'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function correoDeAvisos(UsuarioActual $actual): JsonResponse
    {
        return new JsonResponse(['email' => $this->usuarios->persona($actual->usuario())?->correo]);
    }

    #[Route('/me/notification-email', methods: ['PUT'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    #[Limite('5/minute')]
    public function cambiarCorreoDeAvisos(Request $request, UsuarioActual $actual): Response
    {
        $entrada = Peticion::json($request);
        [, $correo] = $entrada->campo(new Campo('email', Campo::CORREO, true), true);
        $contrasena = $entrada->texto('current_password', min: 1, max: 128);
        $entrada->validar();
        $this->mailbox->changeOwn($actual->usuario(), (string) $correo, (string) $contrasena, ClienteHttp::ip($request), ClienteHttp::userAgent($request));

        return new Response(null, 204);
    }

    /** La respuesta de una sesión abierta o renovada: el access en el cuerpo y el refresh (y la marca del equipo) en sus cookies. */
    private function conSesion(SesionAbierta $sesion): Response
    {
        $respuesta = new JsonResponse($sesion->cuerpo);
        // Lo que firmará la próxima renovación: ahorra preguntarlo.
        $respuesta->headers->set(SessionKeyProof::NONCE_HEADER, $this->nonce($sesion->refresh));
        $this->cookies->abrir($respuesta, $sesion->refresh, $sesion->usuarioId);
        if (null !== $sesion->marcaEquipo && null !== $sesion->marcaExpira) {
            $this->cookies->recordarEquipo($respuesta, $sesion->marcaEquipo, $sesion->marcaExpira);
        }

        return CookiesSesion::sinCache($respuesta);
    }
}

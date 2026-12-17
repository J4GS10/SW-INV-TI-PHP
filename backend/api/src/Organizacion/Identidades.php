<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Autenticacion\CambioContrasena;
use App\Autenticacion\Sesiones;
use App\Config\Ajustes;
use App\Correo\Notificador;
use App\Crud\Esquema;
use App\Db\ContextoRls;
use App\Db\Transaccion;
use App\Dominio\Ident;
use App\Dominio\Reloj;
use App\Dominio\Roles;
use App\Dominio\Usuario;
use App\Dominio\ErrorDominio;
use App\Dominio\ExtraFunction;
use App\ProfilePhoto\Domain\ProfilePhoto;
use App\Repositorio\CredencialesRepositorio;
use App\Repositorio\GobiernoRepositorio;
use App\Repositorio\SesionRepositorio;
use App\Repositorio\UsuarioRepositorio;
use App\Seguridad\Alcance;
use App\Seguridad\BloqueoCuenta;
use App\Seguridad\Contrasenas;
use App\Seguridad\PoliticaContrasenas;
use App\Seguridad\PoliticaSesion;
use App\Crud\Operaciones;
use App\Dominio\Origen;
use App\Dominio\Persona;
use App\Organizacion\Infrastructure\AccountMailboxStore;
use App\Organizacion\Infrastructure\CuentasStore;
use App\Organizacion\Infrastructure\OrganizacionStore;
use App\Organizacion\Infrastructure\SetupStore;

/**
 * Gestión de identidades (SUPER_ADMIN y ADMIN_SEGURIDAD), con las reglas del
 * backend anterior (app/core/roles.py):
 * - SUPER_ADMIN gestiona cualquier cuenta; ADMIN_SEGURIDAD solo consulta y cierra sesiones de las operativas.
 * - Los roles protegidos y el alcance global solo los otorga un SUPER_ADMIN.
 * - Nadie gestiona su propia cuenta desde IAM (para eso está /me).
 * - Nunca se desactiva ni se degrada al último SUPER_ADMIN activo.
 * - Las columnas de identidad (rol, alcance, estado, sedes) se escriben en modo
 *   elevado: el rol restringido de la base no puede tocarlas.
 */
final readonly class Identidades
{
    public function __construct(
        private CuentasStore $cuentas,
        private Transaccion $transaccion,
        private UsuarioRepositorio $usuarios,
        private GobiernoRepositorio $gobierno,
        private CredencialesRepositorio $credenciales,
        private SesionRepositorio $sesiones,
        private Sesiones $cierre,
        private PoliticaContrasenas $politica,
        private PoliticaSesion $politicaSesion,
        private CambioContrasena $cambio,
        private Notificador $notificador,
        private Alcance $alcance,
        private OrganizacionStore $organizacion,
        private ContextoRls $rls,
        private Ajustes $ajustes,
        private BloqueoCuenta $bloqueo,
        private AccountMailbox $mailbox,
        private AccountMailboxStore $mailboxes,
        private SetupStore $setup,
        private Departamentos $departamentos,
        private Operaciones $crud,
    ) {
    }

    // ---- Lectura -----------------------------------------------------------

    /**
     * Whether `$account` is the last one of its role able to sign in. The last SUPER_ADMIN can be neither disabled nor
     * demoted, here or in the scheduled tasks; the last ADMIN_TI only by someone who confirms it. A locked account does
     * not count as a replacement.
     */
    public function isLastOf(string $role, string $account): bool
    {
        return !$this->cuentas->anotherAbleToSignIn($role, $account);
    }

    /**
     * Todas las cuentas en cuatro consultas (cuentas, personas, sedes y funciones), sin importar cuántas sean.
     *
     * @return list<array<string, mixed>>
     */
    public function listar(): array
    {
        $cuentas = $this->cuentas->todas();
        $personas = [];
        foreach ($this->cuentas->personasConCuenta() as $p) {
            $personas[(string) $p['PER_Persona']] = $p;
        }
        $sedes = [];
        foreach ($this->cuentas->sedesPorUsuario() as $s) {
            $sedes[(string) $s['USU_Usuario']][] = $s;
        }

        $functions = $this->cuentas->functions();

        return array_map(fn (array $u): array => $this->armar($u, $personas[(string) $u['PER_Persona']] ?? false, $sedes[(string) $u['USU_Usuario']] ?? [],
            $functions[(string) $u['USU_Usuario']] ?? []), $cuentas);
    }

    /** @return array<string, mixed>|null representación de la API (UsuarioResponse) */
    public function respuesta(string $idHex): ?array
    {
        $u = $this->cuentas->porId($idHex);
        if (false === $u) {
            return null;
        }
        $persona = $this->cuentas->persona($u['PER_Persona']);
        $sedes = $this->cuentas->sedesDe($idHex);

        return $this->armar($u, $persona, $sedes, $this->cuentas->functions($idHex)[$idHex] ?? []);
    }

    /**
     * @param array<string, mixed>             $u       fila de INV_USUARIO (con FOTO_EN)
     * @param array<string, mixed>|false       $persona
     * @param list<array<string, mixed>>       $sedes
     * @param list<string>                     $functions
     *
     * @return array<string, mixed>
     */
    private function armar(array $u, array|false $persona, array $sedes, array $functions): array
    {
        $bool = static fn (mixed $v): bool => 1 === (int) $v;
        $fecha = static fn (mixed $v): ?string => Reloj::iso(Reloj::desdeBd(null === $v ? null : (string) $v));
        $rol = (string) $u['USU_Rol'];
        $sso = $bool($u['USU_SSO_Habilitado']);
        $exentoHasta = Reloj::desdeBd(null === $u['USU_MFA_Exento_Hasta'] ? null : (string) $u['USU_MFA_Exento_Hasta']);
        $exento = null !== $exentoHasta && $exentoHasta > Reloj::ahora();
        $bloqueoAdminHasta = Reloj::desdeBd(null === ($u['USU_Bloqueo_Admin_Hasta'] ?? null) ? null : (string) $u['USU_Bloqueo_Admin_Hasta']);
        $bloqueoAdmin = null !== ($u['USU_Bloqueo_Admin_Motivo'] ?? null) && (null === $bloqueoAdminHasta || $bloqueoAdminHasta > Reloj::ahora());

        return [
            'USU_Usuario' => Ident::aTexto((string) $u['USU_Usuario']),
            'USU_Username' => $u['USU_Username'],
            'USU_Rol' => $rol,
            'USU_Estado' => $bool($u['USU_Estado']),
            'USU_SSO_Habilitado' => $sso,
            'USU_SSO_Provider' => $u['USU_SSO_Provider'],
            'USU_2FA_Habilitado' => $bool($u['USU_2FA_Habilitado']),
            'USU_2FA_Metodo' => $u['USU_2FA_Metodo'],
            'USU_Ultimo_Login' => $fecha($u['USU_Ultimo_Login']),
            'USU_Debe_Cambiar_Password' => $bool($u['USU_Debe_Cambiar_Password']),
            'USU_Bloqueado_Hasta' => $fecha($u['USU_Bloqueado_Hasta']),
            // Bloqueo del administrador, solo si sigue vigente (sin fecha = hasta que lo quite).
            'bloqueo_admin_motivo' => $bloqueoAdmin ? $u['USU_Bloqueo_Admin_Motivo'] : null,
            'bloqueo_admin_hasta' => $bloqueoAdmin ? $fecha($u['USU_Bloqueo_Admin_Hasta']) : null,
            'USU_Intentos_Fallidos' => (int) $u['USU_Intentos_Fallidos'],
            'USU_Password_Cambiada_En' => $fecha($u['USU_Password_Cambiada_En']),
            // Solo si lo definió (TI y técnicos); el código nunca sale del servidor, ni su hash.
            'codigo_operador_configurado' => null !== ($u['USU_Codigo_Operador_Hash'] ?? null),
            'mfa_requerido' => $this->mfaRequerido($rol, $sso),
            // Excepción temporal del MFA (solo si sigue vigente).
            'mfa_exento_hasta' => $exento ? $fecha($u['USU_MFA_Exento_Hasta']) : null,
            'mfa_exento_motivo' => $exento ? $u['USU_MFA_Exento_Motivo'] : null,
            'USU_Alcance_Global' => $bool($u['USU_Alcance_Global']),
            'alcance_global_efectivo' => $bool($u['USU_Alcance_Global']) || \in_array($rol, Roles::SIEMPRE_GLOBALES, true),
            'sedes' => array_map(static fn (array $s): array => ['SED_Sede' => (int) $s['SED_Sede'], 'SED_Nombre' => $s['SED_Nombre']], $sedes),
            'functions' => array_column(ExtraFunction::effective($functions, $rol), 'value'),
            'USU_Creado_En' => $fecha($u['USU_Creado_En']),
            // Correo de avisos propio (null = el del empleado) y si la cuenta no es de ningún empleado.
            'notification_email' => $u['USU_Notification_Email'],
            'without_employee' => false !== $persona && Persona::cuentaSinEmpleado($persona['PER_Email_Corporativo'] ?? null, $u['USU_Notification_Email']),
            'persona' => false === $persona ? null : Esquema::aApi(Entidades::persona(), $persona),
            'foto_url' => ProfilePhoto::url('/api/v1/org/usuarios/'.Ident::aTexto((string) $u['USU_Usuario']).'/foto', $u['FOTO_EN'] ?? null),
            ...Esquema::version($u),
        ];
    }

    /** El rol exige MFA (las cuentas SSO lo delegan en el proveedor solo si SSO_MFA_LOCAL=false). */
    public function mfaRequerido(string $rol, bool $sso): bool
    {
        return $this->politicaSesion->rolExigeMfa($rol) && !($sso && !$this->ajustes->ssoMfaLocal);
    }

    // ---- Alta y edición ----------------------------------------------------

    /**
     * @param array{USU_Username: string, USU_Password: ?string, USU_Rol: string, USU_SSO_Habilitado: bool,
     *     USU_SSO_Provider: ?string, PER_Persona: ?string, USU_Alcance_Global: bool, sedes: list<int>,
     *     notification_email?: ?string, account_name?: ?string, functions?: list<string>} $d sin PER_Persona, una cuenta de administración sin empleado
     *
     * @return array<string, mixed>
     */
    public function crear(array $d, Usuario $solicitante, callable $auditar, ?Origen $origen = null): array
    {
        if (!Roles::puedeAdministrar($solicitante->rol, $d['USU_Rol'])) {
            throw ErrorDominio::prohibido('ONLY_SUPER_ADMIN_CAN_CREATE_ADMINS');
        }
        if (null === $d['USU_Password'] && !$d['USU_SSO_Habilitado']) {
            throw ErrorDominio::invalido('AUTH_METHOD_REQUIRED');
        }
        if (null !== $d['USU_SSO_Provider'] && !$d['USU_SSO_Habilitado']) {
            throw ErrorDominio::invalido('SSO_PROVIDER_REQUIRES_SSO_ENABLED');
        }
        $avisos = self::correoNormalizado($d['notification_email'] ?? null);
        $sinEmpleado = null === $d['PER_Persona'];
        if ($sinEmpleado) {
            $this->exigirCuentaSinEmpleado($d['USU_Rol'], $d['USU_SSO_Habilitado'], $avisos);
            $personaHex = Ident::nuevo();
            $persona = ['PER_Primer_Nombre' => (string) ($d['account_name'] ?? $d['USU_Username']), 'PER_Primer_Apellido' => $d['USU_Username'],
                'PER_Email_Corporativo' => AccountMailbox::internalAddress($personaHex)];
        } else {
            $personaHex = Ident::aHex((string) $d['PER_Persona']);
            $persona = $this->cuentas->personaCompleta($personaHex);
            if (false === $persona) {
                throw ErrorDominio::noEncontrado('PERSONA_NOT_FOUND');
            }
            $avisos = self::correoPropio($avisos, $persona['PER_Email_Corporativo'] ?? null);
        }
        if (null !== $d['USU_Password']) {
            $this->politica->validar($d['USU_Password'], $d['USU_Username'], Persona::desdeFila($persona, $avisos)->datosPersonales());
        }
        if (null !== $this->usuarios->porUsername($d['USU_Username'])) {
            throw ErrorDominio::invalido('USERNAME_ALREADY_EXISTS');
        }
        if (!$sinEmpleado && $this->cuentas->personaTieneCuenta($personaHex)) {
            throw ErrorDominio::invalido('PERSON_ALREADY_HAS_USER');
        }
        $functions = self::functionsFor($d['functions'] ?? [], $d['USU_Rol']);
        $alcance = $this->alcanceNuevo(['global' => false, 'sedes' => []], $d['USU_Rol'], $d['USU_Alcance_Global'], $d['sedes'], $solicitante->rol);
        $id = Ident::nuevo();

        $this->transaccion->ejecutar(function () use ($d, $id, $personaHex, $persona, $sinEmpleado, $avisos, $alcance, $functions, $solicitante, $auditar, $origen): void {
            if ($sinEmpleado) {
                $this->registrarTitular($personaHex, $persona, $origen ?? new Origen());
            }
            $this->alcance->elevado(function () use ($d, $id, $personaHex, $alcance, $avisos, $functions, $solicitante): void {
                $this->cuentas->crear(['id' => $id, 'u' => $d['USU_Username'], 'h' => null === $d['USU_Password'] ? null : Contrasenas::hashear($d['USU_Password']),
                    'r' => $d['USU_Rol'], 'sso' => $d['USU_SSO_Habilitado'] ? 1 : 0, 'prov' => $d['USU_SSO_Provider'], 'g' => $alcance['global'] ? 1 : 0,
                    // Contraseña elegida por un administrador: temporal, se cambia en el primer inicio.
                    'debe' => null !== $d['USU_Password'] ? 1 : 0, 'p' => $personaHex], Reloj::ahora());
                if (null !== $avisos) {
                    $this->mailboxes->setNotificationEmail($id, $avisos);
                }
                $this->guardarSedes($id, $alcance['sedes']);
                $this->cuentas->replaceFunctions($id, $functions, $solicitante->id);
            });
            $auditar('CREATE', 'INV_USUARIO', [
                'username' => $d['USU_Username'], 'rol' => $d['USU_Rol'], 'sso_habilitado' => $d['USU_SSO_Habilitado'],
                'sso_provider' => $d['USU_SSO_Provider'], 'password_interna' => null !== $d['USU_Password'],
                'sin_empleado' => $sinEmpleado, 'correo_avisos' => $avisos, 'functions' => $functions,
                'alcance' => ['global' => $alcance['global'] || \in_array($d['USU_Rol'], Roles::SIEMPRE_GLOBALES, true), 'sedes' => $alcance['sedes']],
            ]);
        });

        return (array) $this->respuesta($id);
    }

    /**
     * @param array<string, mixed> $c campos enviados (USU_Password, USU_Rol, USU_Estado, USU_SSO_Habilitado,
     *                                USU_SSO_Provider, USU_Alcance_Global, sedes) y el correo de su persona (PER_Email_Corporativo)
     *
     * @return array<string, mixed>
     */
    public function actualizar(string $objetivoHex, array $c, Usuario $solicitante, callable $auditar, ?string $ip, bool $confirmed = false): array
    {
        $objetivo = $this->usuarios->porId($objetivoHex) ?? throw ErrorDominio::noEncontrado('USER_NOT_FOUND');
        if ($objetivo->id === $solicitante->id) {
            throw ErrorDominio::prohibido('CANNOT_MODIFY_OWN_ACCOUNT');
        }
        $fila = (array) $this->cuentas->porId($objetivoHex);
        $rolAntes = $objetivo->rol;
        $estadoAntes = $objetivo->activo;
        $ssoAntes = 1 === (int) $fila['USU_SSO_Habilitado'];
        $proveedorAntes = $fila['USU_SSO_Provider'];

        if (Roles::SUPER_ADMIN === $objetivo->rol && Roles::SUPER_ADMIN !== $solicitante->rol) {
            throw ErrorDominio::prohibido('CANNOT_MODIFY_SUPER_ADMIN');
        }
        if (!Roles::puedeAdministrar($solicitante->rol, $objetivo->rol)) {
            throw ErrorDominio::prohibido('INSUFFICIENT_PERMISSIONS');
        }
        $rolNuevo = $c['USU_Rol'] ?? null;
        // Anti-escalada: los roles protegidos solo los otorga un SUPER_ADMIN.
        if (null !== $rolNuevo && !Roles::puedeAdministrar($solicitante->rol, $rolNuevo)) {
            throw ErrorDominio::prohibido('ONLY_SUPER_ADMIN_CAN_GRANT_ADMIN_ROLES');
        }
        // Una cuenta global solo cambia de rol por un SUPER_ADMIN (salvo que se le quite el global).
        if (null !== $rolNuevo && $rolNuevo !== $objetivo->rol && $objetivo->alcanceGlobal
            && false !== ($c['USU_Alcance_Global'] ?? null) && !Roles::puedeOtorgarAlcanceGlobal($solicitante->rol)) {
            throw ErrorDominio::prohibido('ONLY_SUPER_ADMIN_CAN_CHANGE_ROLE_OF_GLOBAL_ACCOUNT');
        }
        $desactiva = false === ($c['USU_Estado'] ?? null);
        $degrada = null !== $rolNuevo && Roles::SUPER_ADMIN !== $rolNuevo;
        if (Roles::SUPER_ADMIN === $objetivo->rol && ($desactiva || $degrada)
            && $this->isLastOf(Roles::SUPER_ADMIN, $objetivoHex)) {
            throw ErrorDominio::invalido('CANNOT_DISABLE_LAST_SUPER_ADMIN');
        }
        if (Roles::ADMIN_TI === $objetivo->rol && $objetivo->activo && ($desactiva || (null !== $rolNuevo && Roles::ADMIN_TI !== $rolNuevo))
            && !$confirmed && $this->isLastOf(Roles::ADMIN_TI, $objetivoHex)) {
            throw ErrorDominio::conflicto('LAST_IT_ADMIN_NEEDS_CONFIRMATION');
        }
        $password = $c['USU_Password'] ?? null;
        if (null !== $password) {
            $this->cambio->validar($objetivo, $password);
        }
        $ssoDespues = $c['USU_SSO_Habilitado'] ?? $ssoAntes;
        if (null !== ($c['USU_SSO_Provider'] ?? null) && !$ssoDespues) {
            throw ErrorDominio::invalido('SSO_PROVIDER_REQUIRES_SSO_ENABLED');
        }
        if (!$ssoDespues && null === $objetivo->passwordHash && null === $password) {
            throw ErrorDominio::invalido('PASSWORD_REQUIRED_WHEN_SSO_DISABLED');
        }
        $rolFinal = $rolNuevo ?? $objetivo->rol;
        // Sin enviarlas se conservan las que sirven al rol nuevo; enviar una que no le corresponde se rechaza.
        $functionsBefore = array_column($objetivo->functions, 'value');
        $functions = \array_key_exists('functions', $c) ? self::functionsFor($c['functions'] ?? [], $rolFinal)
            : array_column(ExtraFunction::effective($functionsBefore, $rolFinal), 'value');
        unset($c['functions']);
        $accesoRevocado = $estadoAntes && $desactiva;
        // A ese correo llegan los enlaces para restablecer la clave: solo se cambia desde la cuenta.
        $personaHex = (string) $fila['PER_Persona'];
        $persona = (array) $this->cuentas->personaCompleta($personaHex);
        $correoAntes = (string) ($persona['PER_Email_Corporativo'] ?? '');
        $avisosAntes = $objetivo->correoAvisos;
        $avisos = \array_key_exists('notification_email', $c) ? self::correoNormalizado($c['notification_email']) : $avisosAntes;
        unset($c['notification_email']);
        $sinEmpleado = Persona::cuentaSinEmpleado($correoAntes, $avisosAntes);
        if ($sinEmpleado) {
            // Conserva el SSO que ya tuviera la cuenta raíz; no se le puede dar a una que no es de nadie.
            $this->exigirCuentaSinEmpleado($rolFinal, $ssoDespues && !$ssoAntes, $avisos);
            if (isset($c['PER_Email_Corporativo'])) {
                throw ErrorDominio::invalido('ACCOUNT_HAS_NO_EMPLOYEE');
            }
        } else {
            $avisos = self::correoPropio($avisos, $c['PER_Email_Corporativo'] ?? $correoAntes);
        }
        $cambiaAvisos = $avisos !== $avisosAntes;
        $alcanceAntes = ['global' => $objetivo->alcanceGlobal, 'sedes' => $objetivo->idsSedes()];
        sort($alcanceAntes['sedes']);
        $alcance = $this->alcanceNuevo($alcanceAntes, $rolFinal,
            \array_key_exists('USU_Alcance_Global', $c) ? $c['USU_Alcance_Global'] : null,
            \array_key_exists('sedes', $c) ? $c['sedes'] : null, $solicitante->rol);
        $correo = mb_strtolower(trim((string) ($c['PER_Email_Corporativo'] ?? $correoAntes)));
        unset($c['PER_Email_Corporativo']);
        $cambiaCorreo = $correo !== mb_strtolower($correoAntes);

        $this->transaccion->ejecutar(function () use ($functions, $functionsBefore, $solicitante, $sinEmpleado, $avisos, $avisosAntes, $cambiaAvisos, $cambiaCorreo, $correo, $correoAntes, $personaHex, $objetivo, $objetivoHex, $c, $password, $alcance, $alcanceAntes, $accesoRevocado, $rolAntes, $estadoAntes, $ssoAntes, $proveedorAntes, $auditar): void {
            if (null !== $password) {
                $this->cambio->aplicar($objetivo, $password, false);
                // Fijada por un administrador → temporal (cambio obligatorio).
                $this->cuentas->exigirCambioDeContrasena($objetivoHex);
            }
            $this->alcance->elevado(function () use ($objetivoHex, $c, $alcance, $alcanceAntes, $functions, $solicitante): void {
                $cambios = ['USU_Alcance_Global' => $alcance['global'] ? 1 : 0];
                foreach (['USU_Rol', 'USU_Estado', 'USU_SSO_Habilitado', 'USU_SSO_Provider'] as $columna) {
                    if (\array_key_exists($columna, $c)) {
                        $cambios[$columna] = \is_bool($c[$columna]) ? ($c[$columna] ? 1 : 0) : $c[$columna];
                    }
                }
                $this->cuentas->actualizar($objetivoHex, $cambios);
                if ($alcance['sedes'] !== $alcanceAntes['sedes']) {
                    $this->guardarSedes($objetivoHex, $alcance['sedes']);
                }
                $this->cuentas->replaceFunctions($objetivoHex, $functions, $solicitante->id);
            });
            if ($cambiaCorreo) {
                $this->mailbox->handOver($correo);
                if ($this->alcance->elevado(fn (): bool => $this->organizacion->existeCorreo($correo))) {
                    throw ErrorDominio::invalido('EMAIL_ALREADY_EXISTS');
                }
                $this->alcance->elevado(fn () => $this->cuentas->cambiarCorreo($personaHex, $correo));
            }
            if ($cambiaAvisos) {
                $this->alcance->elevado(function () use ($objetivoHex, $personaHex, $avisos, $sinEmpleado, $correoAntes): void {
                    $this->mailboxes->setNotificationEmail($objetivoHex, $avisos);
                    if ($sinEmpleado && !Persona::esInterno($correoAntes)) {
                        // Seguía con la dirección real: la suelta, porque sus avisos ya van a otra.
                        $this->mailboxes->setPersonEmail($personaHex, AccountMailbox::internalAddress($personaHex));
                    }
                });
            }
            if ($cambiaCorreo || $cambiaAvisos) {
                // Un enlace o un código pedido antes salió al correo anterior.
                $this->credenciales->invalidarResets($objetivoHex);
                $this->credenciales->invalidarOtps($objetivoHex);
            }
            // Desactivar corta el acceso ya: sin esto, al reactivar la cuenta sus sesiones volvían a valer.
            if ($accesoRevocado) {
                $this->revocarAcceso($objetivoHex);
            }
            $diff = [];
            foreach (['USU_Rol' => $rolAntes, 'USU_Estado' => $estadoAntes, 'USU_SSO_Habilitado' => $ssoAntes, 'USU_SSO_Provider' => $proveedorAntes] as $campo => $antes) {
                if (null !== ($c[$campo] ?? null) && $c[$campo] !== $antes) {
                    $diff[$campo] = ['antes' => $antes, 'despues' => $c[$campo]];
                }
            }
            if ($alcance !== $alcanceAntes) {
                $diff['alcance'] = ['antes' => $alcanceAntes, 'despues' => $alcance];
            }
            if ($functions !== $functionsBefore) {
                $diff['functions'] = ['antes' => $functionsBefore, 'despues' => $functions];
            }
            if ($cambiaCorreo) {
                $diff['PER_Email_Corporativo'] = ['antes' => $correoAntes, 'despues' => $correo];
            }
            if ($cambiaAvisos) {
                $diff['notification_email'] = ['antes' => $avisosAntes, 'despues' => $avisos];
            }
            $cambios = $c;
            unset($cambios['USU_Password']);
            $auditar('UPDATE', 'INV_USUARIO', [
                'target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username, 'cambios' => (object) $cambios,
                'diff' => (object) $diff, 'password_cambiada' => null !== $password, 'acceso_revocado' => $accesoRevocado,
            ]);
        });
        if (null !== $password) {
            $persona = $this->usuarios->persona($objetivo);
            $this->notificador->contrasenaCambiada($persona?->nombreCorto() ?? $objetivo->username, $objetivo->username, $persona?->correo, 'Cambio por administrador', $ip);
        }

        return (array) $this->respuesta($objetivoHex);
    }

    /**
     * @param list<string> $requested already in the closed list
     *
     * @return list<string> in the order of the list
     */
    private static function functionsFor(array $requested, string $role): array
    {
        foreach ($requested as $function) {
            if (!(ExtraFunction::tryFrom($function)?->fits($role) ?? false)) {
                throw ErrorDominio::invalido('FUNCTION_NOT_ALLOWED_FOR_ROLE');
            }
        }

        return array_column(ExtraFunction::effective($requested, $role), 'value');
    }

    /** Solo administran el sistema: nada de lo que hacen depende de quién es el empleado, su área o su sede. */
    private function exigirCuentaSinEmpleado(string $rol, bool $sso, ?string $avisos): void
    {
        if (!\in_array($rol, Roles::SIN_DATOS_DE_NEGOCIO, true)) {
            throw ErrorDominio::invalido('ROLE_REQUIRES_EMPLOYEE');
        }
        // Microsoft y Google identifican al empleado por su correo: esta cuenta no tiene uno propio.
        if ($sso) {
            throw ErrorDominio::invalido('SSO_REQUIRES_EMPLOYEE');
        }
        if (null === $avisos) {
            throw ErrorDominio::invalido('NOTIFICATION_EMAIL_REQUIRED');
        }
    }

    /**
     * El registro que exige la base detrás de una cuenta sin empleado, en el departamento y el cargo de la cuenta raíz.
     *
     * @param array<string, mixed> $persona
     */
    private function registrarTitular(string $personaHex, array $persona, Origen $origen): void
    {
        $departamento = $this->setup->departmentId(InitialSetup::SYSTEM_UNIT)
            ?? (int) $this->departamentos->crear(['DEP_Nombre' => InitialSetup::SYSTEM_UNIT, 'DEP_Codigo_Costos' => null, 'DEP_Descripcion' => null], $origen)['DEP_Departamento'];
        $cargo = $this->setup->positionId(InitialSetup::SYSTEM_UNIT)
            ?? (int) $this->crud->crear(Entidades::cargo(), ['CAR_Nombre' => InitialSetup::SYSTEM_UNIT, 'CAR_Es_Jefatura' => true, 'CAR_Descripcion' => null], $origen, ['nombre' => InitialSetup::SYSTEM_UNIT])['CAR_Cargo'];
        $this->alcance->elevado(fn () => $this->mailboxes->createHolder($personaHex, (string) $persona['PER_Primer_Nombre'], (string) $persona['PER_Primer_Apellido'],
            (string) $persona['PER_Email_Corporativo'], $departamento, $cargo));
    }

    private static function correoNormalizado(mixed $correo): ?string
    {
        $correo = mb_strtolower(trim((string) $correo));

        return '' === $correo ? null : $correo;
    }

    /** El de avisos solo se guarda si es otro que el del empleado (igual significaría «cuenta sin empleado»). */
    private static function correoPropio(?string $avisos, mixed $delEmpleado): ?string
    {
        return $avisos === self::correoNormalizado($delEmpleado) ? null : $avisos;
    }

    // ---- Acciones administrativas -----------------------------------------

    /** Cuenta objetivo de una acción administrativa, validando la jerarquía. */
    private function conSesionesGestionables(string $objetivoHex, Usuario $solicitante): Usuario
    {
        $objetivo = $this->usuarios->porId($objetivoHex) ?? throw ErrorDominio::noEncontrado('USER_NOT_FOUND');
        if ($objetivo->id === $solicitante->id) {
            throw ErrorDominio::prohibido('CANNOT_MODIFY_OWN_ACCOUNT');
        }
        if (!Roles::puedeCerrarSesiones($solicitante->rol, $objetivo->rol)) {
            throw ErrorDominio::prohibido('INSUFFICIENT_PERMISSIONS');
        }

        return $objetivo;
    }

    public function gestionable(string $objetivoHex, Usuario $solicitante): Usuario
    {
        $objetivo = $this->usuarios->porId($objetivoHex) ?? throw ErrorDominio::noEncontrado('USER_NOT_FOUND');
        if ($objetivo->id === $solicitante->id) {
            throw ErrorDominio::prohibido('CANNOT_MODIFY_OWN_ACCOUNT');
        }
        if (!Roles::puedeAdministrar($solicitante->rol, $objetivo->rol)) {
            throw ErrorDominio::prohibido('INSUFFICIENT_PERMISSIONS');
        }

        return $objetivo;
    }

    /**
     * Contraseña TEMPORAL aleatoria (se devuelve una sola vez): cambio obligatorio
     * en el próximo inicio, cuenta desbloqueada y todas sus sesiones cerradas.
     */
    public function restablecerContrasena(string $objetivoHex, Usuario $solicitante, callable $auditar, ?string $ip): string
    {
        $objetivo = $this->gestionable($objetivoHex, $solicitante);
        $fila = (array) $this->cuentas->porId($objetivoHex);
        if (1 === (int) $fila['USU_SSO_Habilitado'] && null === $objetivo->passwordHash) {
            throw ErrorDominio::invalido('SSO_ONLY_ACCOUNT');
        }
        $temporal = $this->politica->generarTemporal($objetivo->username);
        $this->transaccion->ejecutar(function () use ($objetivo, $objetivoHex, $temporal, $auditar): void {
            $this->cambio->aplicar($objetivo, $temporal, true);
            $this->cuentas->exigirCambioDeContrasena($objetivoHex);
            $auditar('PASSWORD_RESET_BY_ADMIN', 'INV_USUARIO', ['target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username]);
        });
        $persona = $this->usuarios->persona($objetivo);
        $this->notificador->contrasenaCambiada($persona?->nombreCorto() ?? $objetivo->username, $objetivo->username, $persona?->correo, 'admin', $ip);

        return $temporal;
    }

    /** Reset del 2FA (p. ej. teléfono perdido): cierra sus sesiones; si su rol lo exige, re-enrola. */
    public function restablecer2fa(string $objetivoHex, Usuario $solicitante, callable $auditar): void
    {
        $objetivo = $this->gestionable($objetivoHex, $solicitante);
        $this->transaccion->ejecutar(function () use ($objetivo, $objetivoHex, $auditar): void {
            $estaba = $objetivo->dosFactoresHabilitado;
            $objetivo->dosFactoresHabilitado = false;
            $objetivo->dosFactoresMetodo = null;
            $objetivo->dosFactoresSecreto = null;
            $this->usuarios->guardarDosFactores($objetivo);
            $this->credenciales->borrarRecuperacion($objetivoHex);
            $this->credenciales->invalidarOtps($objetivoHex);
            $this->gobierno->revocarTodo($objetivoHex, Reloj::ahora()->modify('+1 year'));
            $auditar('2FA_RESET_BY_ADMIN', 'INV_USUARIO', ['target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username, 'estaba_habilitado' => $estaba]);
        });
    }

    /** Quita los dos bloqueos: el de intentos fallidos (y sus IP) y el que puso el administrador. */
    public function desbloquear(string $objetivoHex, Usuario $solicitante, callable $auditar): void
    {
        $objetivo = $this->gestionable($objetivoHex, $solicitante);
        $this->transaccion->ejecutar(function () use ($objetivo, $objetivoHex, $auditar): void {
            $estaba = null !== $objetivo->bloqueadoHasta;
            $previos = $objetivo->bloqueosConsecutivos;
            // También las IP bloqueadas por fallos desde ellas (fase 8).
            $this->bloqueo->limpiar($objetivo);
            $this->usuarios->guardarEstadoAcceso($objetivo);
            $this->usuarios->guardarBloqueoAdministrativo($objetivoHex, null, null);
            $auditar('ACCOUNT_UNLOCKED_BY_ADMIN', 'INV_USUARIO', ['target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username,
                'estaba_bloqueado' => $estaba, 'bloqueos_consecutivos' => $previos, 'bloqueo_admin_motivo' => $objetivo->bloqueoAdminMotivo]);
        });
    }

    /**
     * Bloqueo administrativo: la cuenta no entra (contraseña, SSO ni sesiones abiertas) hasta `$hasta`
     * (null = hasta que el administrador la desbloquee). Sus sesiones se cierran en el acto.
     * A diferencia de desactivarla, la cuenta sigue activa: es una suspensión, con su motivo.
     */
    public function bloquear(string $objetivoHex, Usuario $solicitante, callable $auditar, string $motivo, ?string $hastaDia, bool $confirmed = false): void
    {
        // Cinco espacios no son un motivo: sin texto real, el bloqueo no quedaría explicado en la auditoría.
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw ErrorDominio::noProcesable('LOCK_REASON_REQUIRED');
        }
        $objetivo = $this->gestionable($objetivoHex, $solicitante);
        // Suspender al único administrador de TI deja la operación igual de parada que desactivarlo.
        if (Roles::ADMIN_TI === $objetivo->rol && $objetivo->activo && !$confirmed && $this->isLastOf(Roles::ADMIN_TI, $objetivoHex)) {
            throw ErrorDominio::conflicto('LAST_IT_ADMIN_NEEDS_CONFIRMATION');
        }
        $hasta = null;
        if (null !== $hastaDia) {
            // Hasta el final de ese día en la zona de la empresa; una fecha imposible (31 de febrero) no se corre al mes siguiente.
            [$a, $m, $d] = array_map('intval', explode('-', $hastaDia));
            if (!checkdate($m, $d, $a)) {
                throw ErrorDominio::noProcesable('INVALID_PARAMETER_VALUE');
            }
            $hasta = (new \DateTimeImmutable(\sprintf('%04d-%02d-%02d 23:59:59', $a, $m, $d), new \DateTimeZone($this->ajustes->zonaHoraria)))
                ->setTimezone(new \DateTimeZone('UTC'));
            if ($hasta <= Reloj::ahora()) {
                throw ErrorDominio::noProcesable('LOCK_UNTIL_MUST_BE_FUTURE');
            }
        }
        $this->transaccion->ejecutar(function () use ($objetivo, $objetivoHex, $auditar, $motivo, $hasta): void {
            $this->cuentas->bloquear($objetivoHex);
            $this->usuarios->guardarBloqueoAdministrativo($objetivoHex, $motivo, $hasta);
            $this->gobierno->revocarTodo($objetivoHex, Reloj::ahora()->modify('+1 year'));
            $auditar('ACCOUNT_LOCKED_BY_ADMIN', 'INV_USUARIO', ['target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username,
                'motivo' => $motivo, 'hasta' => Reloj::iso($hasta)]);
        });
    }

    public function revocarSesiones(string $objetivoHex, Usuario $solicitante, callable $auditar): void
    {
        $objetivo = $this->conSesionesGestionables($objetivoHex, $solicitante);
        $this->transaccion->ejecutar(function () use ($objetivo, $objetivoHex, $auditar): void {
            $this->gobierno->revocarTodo($objetivoHex, Reloj::ahora()->modify('+1 year'));
            $auditar('SESSIONS_REVOKED_BY_ADMIN', 'INV_USUARIO', ['target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username]);
        });
    }

    /** @return list<array<string, mixed>> */
    public function sesionesDe(string $objetivoHex, Usuario $solicitante): array
    {
        $objetivo = $this->usuarios->porId($objetivoHex) ?? throw ErrorDominio::noEncontrado('USER_NOT_FOUND');
        if ($objetivo->id !== $solicitante->id && !Roles::puedeCerrarSesiones($solicitante->rol, $objetivo->rol)) {
            throw ErrorDominio::prohibido('INSUFFICIENT_PERMISSIONS');
        }

        return array_map(static fn (array $s): array => SesionRepositorio::serializar($s), $this->sesiones->activas($objetivoHex));
    }

    public function cerrarSesion(string $objetivoHex, string $sesionId, Usuario $solicitante, callable $auditar): void
    {
        $objetivo = $this->conSesionesGestionables($objetivoHex, $solicitante);
        $sesion = $this->sesiones->obtener($sesionId);
        if (null === $sesion || $sesion['usuario'] !== $objetivoHex) {
            throw ErrorDominio::noEncontrado('SESSION_NOT_FOUND');
        }
        $this->transaccion->ejecutar(function () use ($objetivo, $objetivoHex, $sesion, $sesionId, $auditar): void {
            if ($this->cierre->cerrar($sesion['id'], $objetivoHex, 'cerrada_por_administrador')) {
                $auditar('SESSION_CLOSED', 'SYS_SESION', ['target_id' => Ident::aTexto($objetivoHex), 'target_username' => $objetivo->username,
                    'sesion' => $sesionId, 'dispositivo' => $sesion['dispositivo'], 'por' => 'administrador']);
            }
        });
    }

    /**

     * Sesiones activas de todas las cuentas, con su titular (panel de seguridad).

     *

     * @return list<array<string, mixed>>

     */
    public function todasLasSesiones(Usuario $solicitante): array
    {
        $filas = $this->cuentas->sesionesAbiertas(Reloj::ahora());

        return array_map(function (array $f) use ($solicitante): array {
            $sesion = (array) $this->sesiones->obtener((string) $f['SES_Sesion']);

            return [...SesionRepositorio::serializar($sesion), 'username' => $f['USU_Username'], 'rol' => $f['USU_Rol'],
                'nombre' => null === $f['PER_Primer_Nombre'] ? $f['USU_Username'] : "{$f['PER_Primer_Nombre']} {$f['PER_Primer_Apellido']}",
                'gestionable' => Roles::puedeCerrarSesiones($solicitante->rol, (string) $f['USU_Rol'])];
        }, $filas);
    }

    /**

     * Indicadores del panel de seguridad y la política vigente.

     *

     * @return array<string, mixed>

     */
    public function resumenSeguridad(): array
    {
        $ahora = Reloj::ahora();
        $usuarios = $this->cuentas->resumenDeAcceso();
        $activos = array_values(array_filter($usuarios, static fn (array $u): bool => 1 === (int) $u['USU_Estado']));
        $global = static fn (array $u): bool => 1 === (int) $u['USU_Alcance_Global'] || \in_array($u['USU_Rol'], Roles::SIEMPRE_GLOBALES, true);
        $conMfa = \count(array_filter($activos, static fn (array $u): bool => 1 === (int) $u['USU_2FA_Habilitado']));
        $a = $this->ajustes;

        return [
            'sesiones_activas' => $this->cuentas->cuantasSesionesAbiertas($ahora),
            'usuarios_alcance_global' => \count(array_filter($activos, static fn (array $u): bool => \in_array($u['USU_Rol'], Roles::CON_ALCANCE, true) && $global($u))),
            'usuarios_sin_alcance' => \count(array_filter($activos, static fn (array $u): bool => \in_array($u['USU_Rol'], Roles::CON_ALCANCE, true) && !$global($u) && 0 === (int) $u['SEDES'])),
            'rls_base_datos' => $this->rls->capaActiva(),
            'usuarios_activos' => \count($activos),
            'usuarios_inactivos' => \count($usuarios) - \count($activos),
            'con_mfa' => $conMfa,
            'cobertura_mfa' => [] === $activos ? 0 : (int) round(100 * $conMfa / \count($activos)),
            'mfa_pendiente_obligatorio' => \count(array_filter($activos, fn (array $u): bool => $this->mfaRequerido((string) $u['USU_Rol'], 1 === (int) $u['USU_SSO_Habilitado']) && 1 !== (int) $u['USU_2FA_Habilitado'])),
            'bloqueados' => \count(array_filter($activos, static fn (array $u): bool => null !== $u['USU_Bloqueado_Hasta'] && Reloj::desdeBd((string) $u['USU_Bloqueado_Hasta']) > $ahora
                || null !== $u['USU_Bloqueo_Admin_Motivo'] && (null === $u['USU_Bloqueo_Admin_Hasta'] || Reloj::desdeBd((string) $u['USU_Bloqueo_Admin_Hasta']) > $ahora))),
            'cambio_password_pendiente' => \count(array_filter($activos, static fn (array $u): bool => 1 === (int) $u['USU_Debe_Cambiar_Password'])),
            'politica' => [
                'mfa_roles_obligatorios' => (static function (array $r): array { sort($r); return $r; })(array_values(array_filter($a->rolesConMfa, $this->politicaSesion->rolExigeMfa(...)))),
                'password_longitud_minima' => $a->passwordLongitudMin,
                'password_mayuscula' => $a->passwordMayuscula,
                'password_minuscula' => $a->passwordMinuscula,
                'password_digito' => $a->passwordDigito,
                'password_simbolo' => $a->passwordSimbolo,
                'bloqueo_intentos' => $a->bloqueoUmbral,
                'bloqueo_minutos' => $a->bloqueoMinutos,
                'bloqueo_progresivo_tope_minutos' => $a->bloqueoMaxMinutos,
                'sesion_inactividad_minutos' => $a->sesionInactividadMinutos,
                'sesion_maxima_horas' => $a->sesionMaxHoras,
                'password_historial' => $a->passwordHistorial,
                'password_bloquea_comunes' => true,
                'aviso_dispositivo_nuevo' => $a->avisoDispositivoNuevo,
                'cuentas_inactivas_dias' => $a->cuentasInactivasDias,
                'auditoria_retencion_dias' => $a->auditoriaRetencionDias,
            ],
        ];
    }

    /**
     * Cuenta desactivada: revoca sus tokens y cierra sesiones, y anula los enlaces
     * de restablecimiento y códigos por correo pendientes.
     */
    public function revocarAcceso(string $usuarioHex): void
    {
        $this->gobierno->revocarTodo($usuarioHex, Reloj::ahora()->modify('+'.($this->ajustes->refreshDias + 1).' days'));
        $this->credenciales->invalidarResets($usuarioHex);
        $this->credenciales->invalidarOtps($usuarioHex);
    }

    /**
     * Alcance resultante. Reglas: SUPER_ADMIN y ADMIN_SEGURIDAD son globales por rol
     * (se ignora lo enviado); solo un SUPER_ADMIN otorga el global; un rol de
     * inventario debe quedar con alcance global o al menos una sede.
     *
     * @param array{global: bool, sedes: list<int>} $antes
     * @param list<int>|null                        $sedes
     *
     * @return array{global: bool, sedes: list<int>}
     */
    private function alcanceNuevo(array $antes, string $rol, ?bool $global, ?array $sedes, string $rolSolicitante): array
    {
        if (\in_array($rol, Roles::SIEMPRE_GLOBALES, true)) {
            [$global, $sedes] = [false, []];
        }
        $nuevoGlobal = $global ?? $antes['global'];
        if ($nuevoGlobal && !$antes['global'] && !Roles::puedeOtorgarAlcanceGlobal($rolSolicitante)) {
            throw ErrorDominio::prohibido('ONLY_SUPER_ADMIN_CAN_GRANT_GLOBAL_SCOPE');
        }
        $nuevasSedes = null === $sedes ? $antes['sedes'] : $this->sedesValidas($sedes);
        if ($nuevoGlobal) {
            $nuevasSedes = [];
        }
        if (\in_array($rol, Roles::CON_ALCANCE, true) && !$nuevoGlobal && [] === $nuevasSedes) {
            throw ErrorDominio::invalido('SCOPE_REQUIRED');
        }

        return ['global' => $nuevoGlobal, 'sedes' => $nuevasSedes];
    }

    /**

     * @param list<int> $sedes

     *

     * @return list<int>

     */
    private function sedesValidas(array $sedes): array
    {
        $ids = array_values(array_unique($sedes));
        sort($ids);
        if (\count($this->cuentas->sedesExistentes($ids)) !== \count($ids)) {
            throw ErrorDominio::invalido('SEDE_NOT_FOUND');
        }

        return $ids;
    }

    /** @param list<int> $sedes */
    private function guardarSedes(string $usuarioHex, array $sedes): void
    {
        $this->cuentas->reemplazarSedes($usuarioHex, $sedes);
    }
}

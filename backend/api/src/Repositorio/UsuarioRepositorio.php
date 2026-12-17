<?php

declare(strict_types=1);

namespace App\Repositorio;

use App\Dominio\Persona;
use App\Dominio\Reloj;
use App\Dominio\Usuario;
use Doctrine\DBAL\Connection;

final readonly class UsuarioRepositorio
{
    private const string COLUMNAS = 'u."USU_Usuario", u."USU_Username", u."USU_Password_Hash", u."USU_Rol", '
        .'u."USU_Estado", u."USU_Alcance_Global", u."PER_Persona", u."USU_Debe_Cambiar_Password", '
        .'u."USU_2FA_Habilitado", u."USU_2FA_Metodo", u."USU_2FA_Secret", u."USU_2FA_Ultimo_Paso", '
        .'u."USU_Intentos_Fallidos", u."USU_Bloqueado_Hasta", u."USU_Bloqueos_Consecutivos", '
        .'u."USU_Ultimo_Bloqueo", u."USU_Ultimo_Login", u."USU_SSO_Habilitado", u."USU_SSO_Provider", '
        .'u."USU_MFA_Exento_Hasta", u."USU_MFA_Omitido_En", u."USU_Bloqueo_Admin_Motivo", u."USU_Bloqueo_Admin_Hasta", u."USU_Notification_Email", '
        // Con la cuenta, en la misma consulta: quitar una función rige desde la siguiente petición.
        .'(SELECT LISTAGG(f.AFN_FUNCTION, \',\') FROM SEC_ACCOUNT_FUNCTION f WHERE f.AFN_USU_ACCOUNT = u."USU_Usuario") "FUNCTIONS"';

    public function __construct(private Connection $conexion)
    {
    }

    public function porUsername(string $username): ?Usuario
    {
        return $this->uno('u."USU_Username" = :v', $username);
    }

    public function porId(string $idHex): ?Usuario
    {
        return $this->uno('u."USU_Usuario" = :v', $idHex);
    }

    /** Cuentas como máximo en un mensaje de restablecimiento. */
    private const int MAX_POR_CORREO = 10;

    /**
     * Para restablecer la contraseña: la cuenta con ese username o, si no hay, todas las que usan ese correo, sea el
     * de su empleado o el de avisos de la cuenta (varias pueden compartir buzón).
     *
     * @return list<Usuario>
     */
    public function porUsernameOCorreo(string $identificador): array
    {
        $cuenta = $this->porUsername($identificador);
        if (null !== $cuenta) {
            return [$cuenta];
        }

        return array_map(fn (array $fila): Usuario => $this->conSedes(Usuario::desdeFila($fila)), $this->conexion->fetchAllAssociative(
            'SELECT '.self::COLUMNAS.' FROM "INV_USUARIO" u WHERE LOWER(u."USU_Notification_Email") = LOWER(:v) OR u."PER_Persona" IN '
            .'(SELECT p."PER_Persona" FROM "INV_PERSONA" p WHERE LOWER(TRIM(p."PER_Email_Corporativo")) = LOWER(:v)) '
            .'ORDER BY u."USU_Username" FETCH FIRST '.self::MAX_POR_CORREO.' ROWS ONLY', ['v' => $identificador]));
    }

    /** Cuenta cuya persona tiene ese correo corporativo (sin distinguir mayúsculas). */
    public function porCorreoPersona(string $correo): ?Usuario
    {
        return $this->uno(
            'u."PER_Persona" = (SELECT p."PER_Persona" FROM "INV_PERSONA" p '
            .'WHERE LOWER(p."PER_Email_Corporativo") = LOWER(:v) FETCH FIRST 1 ROWS ONLY)',
            trim($correo),
        );
    }

    /** El titular, con el correo al que se le escribe: el de avisos de la cuenta o, si no tiene, el suyo. */
    public function persona(Usuario $usuario): ?Persona
    {
        $fila = $this->conexion->fetchAssociative(
            'SELECT p."PER_Primer_Nombre", p."PER_Segundo_Nombre", p."PER_Primer_Apellido", p."PER_Segundo_Apellido", '
            .'p."PER_Email_Corporativo", p."PER_Estado" FROM "INV_PERSONA" p WHERE p."PER_Persona" = :persona',
            ['persona' => $usuario->personaId],
        );

        return false === $fila ? null : Persona::desdeFila($fila, $usuario->correoAvisos);
    }

    /** Persiste intentos, bloqueo, último login y (si se rehízo) el hash. */
    public function guardarEstadoAcceso(Usuario $usuario): void
    {
        $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_Intentos_Fallidos" = :intentos, "USU_Bloqueado_Hasta" = :bloqueado, '
            .'"USU_Bloqueos_Consecutivos" = :bloqueos, "USU_Ultimo_Bloqueo" = :ultimo_bloqueo, '
            .'"USU_Ultimo_Login" = :ultimo_login, "USU_Password_Hash" = :hash WHERE "USU_Usuario" = :id',
            [
                'intentos' => $usuario->intentosFallidos,
                'bloqueado' => Reloj::aBd($usuario->bloqueadoHasta),
                'bloqueos' => $usuario->bloqueosConsecutivos,
                'ultimo_bloqueo' => Reloj::aBd($usuario->ultimoBloqueo),
                'ultimo_login' => Reloj::aBd($usuario->ultimoLogin),
                'hash' => $usuario->passwordHash,
                'id' => $usuario->id,
            ],
        );
    }

    /** Bloqueo administrativo: motivo y fin (null = indefinido), o ambos null para quitarlo. */
    public function guardarBloqueoAdministrativo(string $usuarioHex, ?string $motivo, ?\DateTimeImmutable $hasta): void
    {
        $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_Bloqueo_Admin_Motivo" = :m, "USU_Bloqueo_Admin_Hasta" = :h WHERE "USU_Usuario" = :id',
            ['m' => $motivo, 'h' => Reloj::aBd($hasta), 'id' => $usuarioHex],
        );
    }

    /** Exención temporal del segundo factor: su fin y su motivo, o ambos null para quitarla. */
    public function guardarExencionMfa(string $usuarioHex, ?\DateTimeImmutable $hasta, ?string $motivo): void
    {
        $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_MFA_Exento_Hasta" = :h, "USU_MFA_Exento_Motivo" = :m WHERE "USU_Usuario" = :id',
            ['h' => Reloj::aBd($hasta), 'm' => $motivo, 'id' => $usuarioHex],
        );
    }

    /** Anota la única omisión del segundo factor. false si la cuenta ya la había usado (dos clics a la vez: solo uno la marca). */
    public function marcarMfaOmitido(string $usuarioHex, \DateTimeImmutable $ahora): bool
    {
        return 1 === $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_MFA_Omitido_En" = :now WHERE "USU_Usuario" = :id AND "USU_MFA_Omitido_En" IS NULL',
            ['now' => Reloj::aBd($ahora), 'id' => $usuarioHex],
        );
    }

    /** Contraseña nueva: deja de ser temporal y se limpia el bloqueo por intentos (no el administrativo). */
    public function guardarNuevaContrasena(Usuario $usuario): void
    {
        $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_Password_Hash" = :hash, "USU_Password_Cambiada_En" = :ahora, '
            .'"USU_Debe_Cambiar_Password" = :debe, "USU_Intentos_Fallidos" = :intentos, "USU_Bloqueado_Hasta" = :bloqueado, '
            .'"USU_Bloqueos_Consecutivos" = :bloqueos WHERE "USU_Usuario" = :id',
            [
                'hash' => $usuario->passwordHash,
                'ahora' => Reloj::aBd(Reloj::ahora()),
                'debe' => $usuario->debeCambiarPassword ? 1 : 0,
                'intentos' => $usuario->intentosFallidos,
                'bloqueado' => Reloj::aBd($usuario->bloqueadoHasta),
                'bloqueos' => $usuario->bloqueosConsecutivos,
                'id' => $usuario->id,
            ],
        );
    }

    public function guardarDosFactores(Usuario $usuario): void
    {
        $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_2FA_Habilitado" = :habilitado, "USU_2FA_Metodo" = :metodo, '
            .'"USU_2FA_Secret" = :secreto WHERE "USU_Usuario" = :id',
            [
                'habilitado' => $usuario->dosFactoresHabilitado ? 1 : 0,
                'metodo' => $usuario->dosFactoresMetodo,
                'secreto' => $usuario->dosFactoresSecreto,
                'id' => $usuario->id,
            ],
        );
    }

    /**
     * Consume un paso TOTP de forma ATÓMICA: solo si es posterior al último
     * aceptado. Ante verificaciones simultáneas con el mismo código, gana una.
     */
    public function aceptarPasoTotp(string $usuarioHex, int $paso): bool
    {
        return 1 === $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_2FA_Ultimo_Paso" = :paso WHERE "USU_Usuario" = :id '
            .'AND ("USU_2FA_Ultimo_Paso" IS NULL OR "USU_2FA_Ultimo_Paso" < :paso)',
            ['paso' => $paso, 'id' => $usuarioHex],
        );
    }

    public function preferencias(string $usuarioHex): ?string
    {
        $valor = $this->conexion->fetchOne(
            'SELECT "USU_Preferencias" FROM "INV_USUARIO" WHERE "USU_Usuario" = :id',
            ['id' => $usuarioHex],
        );

        return false === $valor || null === $valor ? null : (string) $valor;
    }

    public function guardarPreferencias(string $usuarioHex, string $json): void
    {
        $this->conexion->executeStatement(
            'UPDATE "INV_USUARIO" SET "USU_Preferencias" = :json WHERE "USU_Usuario" = :id',
            ['json' => $json, 'id' => $usuarioHex],
        );
    }

    private function uno(string $condicion, string $valor): ?Usuario
    {
        $fila = $this->conexion->fetchAssociative(
            'SELECT '.self::COLUMNAS.' FROM "INV_USUARIO" u WHERE '.$condicion,
            ['v' => $valor],
        );

        return false === $fila ? null : $this->conSedes(Usuario::desdeFila($fila));
    }

    private function conSedes(Usuario $usuario): Usuario
    {
        $filas = $this->conexion->fetchAllAssociative(
            'SELECT s."SED_Sede", s."SED_Nombre" FROM "INV_SEDE" s '
            .'JOIN "INV_USUARIO_SEDE" us ON us."SED_Sede" = s."SED_Sede" '
            .'WHERE us."USU_Usuario" = :id ORDER BY s."SED_Nombre"',
            ['id' => $usuario->id],
        );
        $usuario->sedes = array_map(
            static fn (array $f): array => ['id' => (int) $f['SED_Sede'], 'nombre' => (string) $f['SED_Nombre']],
            $filas,
        );

        return $usuario;
    }
}

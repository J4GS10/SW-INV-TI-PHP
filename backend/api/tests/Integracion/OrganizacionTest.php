<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Seguridad\Tokens;
use App\Tests\Soporte\DatosPrueba as D;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** /org: personas con alcance por sede y gestión de identidades (IAM). */
final class OrganizacionTest extends WebTestCase
{
    use \App\Tests\Soporte\Servicios;

    private KernelBrowser $cliente;

    protected function setUp(): void
    {
        $this->cliente = static::createClient();
    }

    public function testPersonasConAlcanceUnicidadGlobalYPermisos(): void
    {
        $a = D::crearSede('A '.D::sufijo());
        $b = D::crearSede('B '.D::sufijo());
        $admin = $this->token(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$a]]));
        $ajena = D::crearPersona($b);
        $dep = (int) D::conexion()->fetchOne('SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO"');
        $car = (int) D::conexion()->fetchOne('SELECT MIN("CAR_Cargo") FROM "INV_CARGO"');
        $correo = 'Ana.'.D::sufijo().'@Pruebas.Local';

        [$e, $p] = $this->pedir('POST', '/api/v1/org/personas', $admin, ['PER_Primer_Nombre' => 'Ana', 'PER_Primer_Apellido' => D::apellido(),
            'PER_Email_Corporativo' => $correo, 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car]);
        self::assertSame(201, $e);
        self::assertSame([mb_strtolower($correo), $a, true], [$p['PER_Email_Corporativo'], $p['SED_Sede'], $p['PER_Estado']], 'Sede implícita: la única del alcance.');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $p['PER_Persona']);
        self::assertArrayHasKey('created_at', $p);

        // El correo es único en toda la empresa, aunque la otra persona esté fuera del alcance.
        $correoAjeno = D::conexion()->fetchOne('SELECT "PER_Email_Corporativo" FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => $ajena]);
        self::assertSame([400, 'EMAIL_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/personas', $admin, ['PER_Primer_Nombre' => 'Otra', 'PER_Primer_Apellido' => 'Persona',
            'PER_Email_Corporativo' => strtoupper((string) $correoAjeno), 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car]));
        self::assertSame([403, 'SEDE_OUT_OF_SCOPE'], $this->detalle('POST', '/api/v1/org/personas', $admin, ['PER_Primer_Nombre' => 'Otra', 'PER_Primer_Apellido' => 'Persona',
            'PER_Email_Corporativo' => 'x'.D::sufijo().'@pruebas.local', 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car, 'SED_Sede' => $b]));

        [, $lista] = $this->pedir('GET', '/api/v1/org/personas', $admin);
        self::assertContains($p['PER_Persona'], array_column($lista, 'PER_Persona'));
        self::assertNotContains(Ident::aTexto($ajena), array_column($lista, 'PER_Persona'));
        self::assertSame([404, 'PERSON_NOT_FOUND'], $this->detalle('GET', '/api/v1/org/personas/'.Ident::aTexto($ajena), $admin));
        self::assertSame([400, 'PERSON_CANNOT_BE_OWN_MANAGER'], $this->detalle('PATCH', "/api/v1/org/personas/{$p['PER_Persona']}", $admin, ['PER_Jefe' => $p['PER_Persona']]));
        self::assertSame(204, $this->pedir('DELETE', "/api/v1/org/personas/{$p['PER_Persona']}", $admin)[0]);
        self::assertFalse($this->pedir('GET', "/api/v1/org/personas/{$p['PER_Persona']}", $admin)[1]['PER_Estado']);

        $consulta = $this->token(D::crearUsuario(['rol' => 'CONSULTA', 'sedes' => [$a]]));
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('GET', '/api/v1/org/personas', $consulta), 'Consulta no ve datos personales.');
        self::assertSame(200, $this->pedir('GET', '/api/v1/org/sedes', $consulta)[0]);
    }

    /** Búsqueda en el servidor: sin tildes ni mayúsculas, todas las palabras, solo el alcance, activas salvo que se pidan. */
    public function testBuscarPersonasEnElServidor(): void
    {
        $a = D::crearSede('A '.D::sufijo());
        $b = D::crearSede('B '.D::sufijo());
        $admin = $this->token(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$a]]));
        $apellido = 'Núñez'.D::sufijo();
        $jose = D::crearPersona($a);
        $baja = D::crearPersona($a);
        $ajena = D::crearPersona($b);
        foreach ([[$jose, 'José', 1], [$baja, 'José', 0], [$ajena, 'José', 1]] as [$id, $nombre, $estado]) {
            D::conexion()->executeStatement('UPDATE "INV_PERSONA" SET "PER_Primer_Nombre" = :n, "PER_Primer_Apellido" = :a, "PER_Estado" = :e WHERE "PER_Persona" = :p',
                ['n' => $nombre, 'a' => $apellido, 'e' => $estado, 'p' => $id]);
        }
        $ids = fn (string $q): array => array_column($this->pedir('GET', '/api/v1/org/personas/buscar?'.$q, $admin)[1], 'PER_Persona');

        self::assertSame([Ident::aTexto($jose)], $ids('q='.urlencode('jose '.mb_strtolower(str_replace('ú', 'u', $apellido)))), 'Sin tildes ni mayúsculas; otra sede no aparece.');
        self::assertSame([Ident::aTexto($jose)], $ids('q='.urlencode("{$apellido} JOSÉ")), 'Las palabras en cualquier orden.');
        self::assertEqualsCanonicalizing([Ident::aTexto($jose), Ident::aTexto($baja)], $ids('q='.urlencode($apellido).'&inactivas=1'));
        self::assertSame([], $ids('q='.urlencode($apellido.' Pedro')), 'Cada palabra debe coincidir.');
        self::assertSame([], $ids('q=j'), 'Con una letra no busca.');
        self::assertSame([], $ids('q='.urlencode('%_')), 'Los comodines de LIKE se buscan como texto.');

        $consulta = $this->token(D::crearUsuario(['rol' => 'CONSULTA', 'sedes' => [$a]]));
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('GET', '/api/v1/org/personas/buscar?q=jose', $consulta));
    }

    /** Al correo llega el enlace para restablecer la clave: quien lleva el padrón no puede quedarse con una cuenta cambiándolo. */
    public function testElCorreoDeUnaCuentaSoloLoCambiaQuienAdministraCuentas(): void
    {
        $sede = D::crearSede('Correo '.D::sufijo());
        $admin = $this->token(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));
        $super = $this->token(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        $correo = static fn (string $persona): string => (string) D::conexion()->fetchOne('SELECT "PER_Email_Corporativo" FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => $persona]);
        foreach (['SUPER_ADMIN', 'ADMIN_SEGURIDAD', 'ADMIN_TI', 'TECNICO'] as $rol) {
            $cuenta = D::crearUsuario(['rol' => $rol, 'sedes' => [$sede]]);
            $ruta = '/api/v1/org/personas/'.Ident::aTexto($cuenta['persona']);
            D::conexion()->executeStatement('UPDATE "INV_PERSONA" SET "SED_Sede" = :s WHERE "PER_Persona" = :p', ['s' => $sede, 'p' => $cuenta['persona']]);
            $antes = $correo($cuenta['persona']);
            self::assertSame([403, 'PERSON_EMAIL_BELONGS_TO_ACCOUNT'], $this->detalle('PATCH', $ruta, $admin, ['PER_Email_Corporativo' => 'mio.'.D::sufijo().'@pruebas.local']), $rol);
            self::assertSame($antes, $correo($cuenta['persona']));
            // El mismo correo, que el formulario siempre envía, no estorba para editar lo demás.
            self::assertSame(200, $this->pedir('PATCH', $ruta, $admin, ['PER_Email_Corporativo' => strtoupper($antes), 'PER_Primer_Nombre' => 'Otra'])[0], $rol);
            self::assertSame('account', $this->pedir('GET', $ruta.'/contexto', $admin)[1]['email_managed_by']);
        }

        // Quien administra cuentas sí lo cambia, y el enlace que se hubiera pedido antes deja de servir.
        D::conexion()->executeStatement('INSERT INTO "SYS_PASSWORD_RESET" ("PRT_Id", "USU_Usuario", "PRT_Token_Hash", "PRT_Expira", "PRT_Usado", "PRT_Creado_En") VALUES (:id, :u, :h, SYSTIMESTAMP + 1, 0, SYSTIMESTAMP)',
            ['id' => Ident::nuevo(), 'u' => $cuenta['id'], 'h' => hash('sha256', D::sufijo())]);
        $nuevo = 'nuevo.'.D::sufijo().'@pruebas.local';
        self::assertSame([400, 'EMAIL_ALREADY_EXISTS'], $this->detalle('PATCH', '/api/v1/org/usuarios/'.Ident::aTexto($cuenta['id']), $super, ['PER_Email_Corporativo' => $correo(D::crearPersona($sede))]));
        [$e, $r] = $this->pedir('PATCH', '/api/v1/org/usuarios/'.Ident::aTexto($cuenta['id']), $super, ['PER_Email_Corporativo' => strtoupper($nuevo)]);
        self::assertSame([200, $nuevo], [$e, $r['persona']['PER_Email_Corporativo']]);
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "SYS_PASSWORD_RESET" WHERE "USU_Usuario" = :u AND "PRT_Usado" = 0', ['u' => $cuenta['id']]));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Entidad_Afectada" = \'INV_USUARIO\' AND "AUD_Snapshot_JSON" LIKE :c', ['c' => '%"despues":"'.$nuevo.'"%']));

        // El de Active Directory se cambia allá: aquí la siguiente sincronización lo repondría.
        $vinculada = D::crearPersona($sede);
        D::conexion()->executeStatement('UPDATE "INV_PERSONA" SET "PER_AD_GUID" = :g WHERE "PER_Persona" = :p', ['g' => $vinculada, 'p' => $vinculada]);
        self::assertSame([409, 'PERSON_EMAIL_FROM_DIRECTORY'], $this->detalle('PATCH', '/api/v1/org/personas/'.Ident::aTexto($vinculada), $admin, ['PER_Email_Corporativo' => 'x.'.D::sufijo().'@pruebas.local']));
        $libre = Ident::aTexto(D::crearPersona($sede));
        self::assertSame(200, $this->pedir('PATCH', "/api/v1/org/personas/{$libre}", $admin, ['PER_Email_Corporativo' => 'y.'.D::sufijo().'@pruebas.local'])[0]);
    }

    public function testTelefonoConPaisYNumeroEnPersonasYProveedores(): void
    {
        $a = D::crearSede('Tel '.D::sufijo());
        $admin = $this->token(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$a]]));
        $dep = (int) D::conexion()->fetchOne('SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO"');
        $car = (int) D::conexion()->fetchOne('SELECT MIN("CAR_Cargo") FROM "INV_CARGO"');
        $persona = static fn (array $extra): array => ['PER_Primer_Nombre' => 'Tere', 'PER_Primer_Apellido' => D::apellido(),
            'PER_Email_Corporativo' => 'tere.'.D::sufijo().'@pruebas.local', 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car, ...$extra];

        // Válido: se guarda atómico (país y solo dígitos) y la base calcula el E.164.
        [$e, $p] = $this->pedir('POST', '/api/v1/org/personas', $admin, $persona(['PER_Telefono_Pais' => '+502', 'PER_Telefono_Numero' => '5555-1234']));
        self::assertSame(201, $e);
        self::assertSame(['502', '55551234', '+50255551234'], [$p['PER_Telefono_Pais'], $p['PER_Telefono_Numero'], $p['PER_Telefono_E164']]);
        $ruta = '/api/v1/org/personas/'.$p['PER_Persona'];

        // Inválidos: largo que no corresponde al país, país inexistente, letras.
        foreach ([['502', '5555123'], ['999', '55551234'], ['1', '55551234'], ['502', 'ABCDEFGH']] as [$pais, $numero]) {
            self::assertSame([400, 'PHONE_INVALID'], $this->detalle('POST', '/api/v1/org/personas', $admin,
                $persona(['PER_Telefono_Pais' => $pais, 'PER_Telefono_Numero' => $numero])), "{$pais} {$numero}");
        }
        // Un número sin país es ambiguo; otro país con su largo correcto sí vale; vacío borra los dos.
        self::assertSame([400, 'PHONE_INVALID'], $this->detalle('PATCH', $ruta, $admin, ['PER_Telefono_Numero' => '22223333']));
        [, $p] = $this->pedir('PATCH', $ruta, $admin, ['PER_Telefono_Pais' => '1', 'PER_Telefono_Numero' => '(305) 555-0100']);
        self::assertSame('+13055550100', $p['PER_Telefono_E164']);
        [, $p] = $this->pedir('PATCH', $ruta, $admin, ['PER_Telefono_Pais' => '502', 'PER_Telefono_Numero' => '']);
        self::assertSame([null, null, null], [$p['PER_Telefono_Pais'], $p['PER_Telefono_Numero'], $p['PER_Telefono_E164']]);

        // Proveedores: mismas reglas.
        [$e, $prv] = $this->pedir('POST', '/api/v1/compras/proveedores', $admin, ['PRV_Nombre' => 'Fonos '.D::sufijo(),
            'PRV_Telefono_Pais' => '52', 'PRV_Telefono_Numero' => '55 1234 5678']);
        self::assertSame([201, '+525512345678'], [$e, $prv['PRV_Telefono_E164']]);
        self::assertSame([400, 'PHONE_INVALID'], $this->detalle('POST', '/api/v1/compras/proveedores', $admin, ['PRV_Nombre' => 'Fonos mal '.D::sufijo(),
            'PRV_Telefono_Pais' => '52', 'PRV_Telefono_Numero' => '5512']));
        // La base también se protege: un par incompleto no entra aunque alguien escriba directo.
        $this->expectException(\Doctrine\DBAL\Exception::class);
        D::conexion()->executeStatement('UPDATE "INV_PROVEEDOR" SET "PRV_Telefono_Pais" = NULL WHERE "PRV_Proveedor" = :p', ['p' => $prv['PRV_Proveedor']]);
    }

    public function testJerarquiaYAntiEscaladaEnIam(): void
    {
        $sede = D::crearSede('S '.D::sufijo());
        $super = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $seg = D::crearUsuario(['rol' => 'ADMIN_SEGURIDAD']);
        $tSeg = $this->token($seg);
        $tSuper = $this->token($super);

        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('GET', '/api/v1/org/usuarios', $this->token(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]))), 'ADMIN_TI no administra cuentas.');

        $persona = D::crearPersona($sede);
        // ADMIN_SEGURIDAD consulta, pero no crea ni modifica cuentas.
        self::assertSame(200, $this->pedir('GET', '/api/v1/org/usuarios', $tSeg)[0]);
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('POST', '/api/v1/org/usuarios', $tSeg, ['USU_Username' => 'u'.D::sufijo(),
            'USU_Password' => 'Zx9!kLm2Qw7r', 'USU_Rol' => 'TECNICO', 'PER_Persona' => Ident::aTexto($persona), 'sedes' => [$sede]]));
        self::assertSame([400, 'SCOPE_REQUIRED'], $this->detalle('POST', '/api/v1/org/usuarios', $tSuper, ['USU_Username' => 'u'.D::sufijo(),
            'USU_Password' => 'Zx9!kLm2Qw7r', 'USU_Rol' => 'TECNICO', 'PER_Persona' => Ident::aTexto($persona)]));
        self::assertSame([422, 'VALIDATION_ERROR'], $this->detalle('POST', '/api/v1/org/usuarios', $tSuper, ['USU_Username' => 'u'.D::sufijo(),
            'USU_Rol' => 'TECNICO', 'PER_Persona' => Ident::aTexto($persona), 'sedes' => [$sede]]), 'Sin contraseña ni SSO.');

        [$e, $nuevo] = $this->pedir('POST', '/api/v1/org/usuarios', $tSuper, ['USU_Username' => 'tec_'.D::sufijo(), 'USU_Password' => 'Zx9!kLm2Qw7r',
            'USU_Rol' => 'TECNICO', 'PER_Persona' => Ident::aTexto($persona), 'sedes' => [$sede]]);
        self::assertSame(201, $e);
        self::assertSame([true, false, [['SED_Sede' => $sede, 'SED_Nombre' => $nuevo['sedes'][0]['SED_Nombre']]], false],
            [$nuevo['USU_Debe_Cambiar_Password'], $nuevo['USU_Alcance_Global'], $nuevo['sedes'], $nuevo['mfa_requerido']]);
        self::assertSame([400, 'PERSON_ALREADY_HAS_USER'], $this->detalle('POST', '/api/v1/org/usuarios', $tSuper, ['USU_Username' => 'otro_'.D::sufijo(),
            'USU_Password' => 'Zx9!kLm2Qw7r', 'USU_Rol' => 'TECNICO', 'PER_Persona' => Ident::aTexto($persona), 'sedes' => [$sede]]));

        $id = $nuevo['USU_Usuario'];
        foreach ([['PATCH', '', ['USU_Rol' => 'ADMIN_TI']], ['PATCH', '', ['sedes' => [$sede]]], ['DELETE', '', null],
            ['POST', '/password/reset', null], ['POST', '/2fa/reset', null], ['POST', '/unlock', null]] as [$metodo, $ruta, $cuerpo]) {
            self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle($metodo, "/api/v1/org/usuarios/{$id}{$ruta}", $tSeg, $cuerpo), $metodo.$ruta);
        }
        self::assertSame(200, $this->pedir('POST', "/api/v1/org/usuarios/{$id}/sessions/revoke", $tSeg)[0], 'Puede cerrar sesiones ante un incidente.');
        self::assertSame([403, 'CANNOT_MODIFY_OWN_ACCOUNT'], $this->detalle('PATCH', '/api/v1/org/usuarios/'.Ident::aTexto($super['id']), $tSuper, ['USU_Estado' => false]));
        // El SUPER_ADMIN otorga y retira el alcance global.
        self::assertSame(200, $this->pedir('PATCH', "/api/v1/org/usuarios/{$id}", $tSuper, ['USU_Alcance_Global' => true])[0]);
        [$e, $editado] = $this->pedir('PATCH', "/api/v1/org/usuarios/{$id}", $tSuper, ['USU_Rol' => 'ADMIN_TI', 'USU_Alcance_Global' => false, 'sedes' => [$sede]]);
        self::assertSame([200, 'ADMIN_TI', false, true], [$e, $editado['USU_Rol'], $editado['USU_Alcance_Global'], $editado['mfa_requerido']]);

        $diff = json_decode((string) D::conexion()->fetchOne(
            'SELECT "AUD_Snapshot_JSON" FROM "INV_AUDITORIA_SISTEMA" WHERE "USU_Usuario" = :u AND "AUD_Accion" = \'UPDATE\' AND "AUD_Entidad_Afectada" = \'INV_USUARIO\' ORDER BY "AUD_Fecha_Hora" DESC FETCH FIRST 1 ROWS ONLY',
            ['u' => $super['id']]), true)['diff'];
        self::assertSame(['antes' => 'TECNICO', 'despues' => 'ADMIN_TI'], $diff['USU_Rol']);
        self::assertSame(['antes' => ['global' => true, 'sedes' => []], 'despues' => ['global' => false, 'sedes' => [$sede]]], $diff['alcance']);
    }

    public function testAccionesAdministrativasSobreUnaCuenta(): void
    {
        $sede = D::crearSede('S '.D::sufijo());
        $objetivo = D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [$sede], 'metodo_2fa' => 'TOTP', 'secreto_totp' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP']);
        $iam = $this->token(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        $id = Ident::aTexto($objetivo['id']);
        $tokenObjetivo = $this->token($objetivo);
        D::conexion()->executeStatement('UPDATE "INV_USUARIO" SET "USU_Intentos_Fallidos" = 5, "USU_Bloqueado_Hasta" = SYS_EXTRACT_UTC(SYSTIMESTAMP) + INTERVAL \'1\' HOUR WHERE "USU_Usuario" = :u', ['u' => $objetivo['id']]);

        self::assertSame([200, ['status' => 'success']], $this->pedir('POST', "/api/v1/org/usuarios/{$id}/unlock", $iam));
        self::assertNull(D::conexion()->fetchOne('SELECT "USU_Bloqueado_Hasta" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $objetivo['id']]));

        [$e, $temporal] = $this->pedir('POST', "/api/v1/org/usuarios/{$id}/password/reset", $iam);
        self::assertSame(200, $e);
        self::assertSame(16, \strlen($temporal['temporary_password']));
        self::assertSame('no-store, private', $this->cliente->getResponse()->headers->get('Cache-Control'));
        self::assertSame(1, (int) D::conexion()->fetchOne('SELECT "USU_Debe_Cambiar_Password" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $objetivo['id']]));
        self::assertSame([401, 'TOKEN_REVOKED'], $this->detalle('GET', '/api/v1/me', $tokenObjetivo), 'Las sesiones previas se cierran.');
        $this->cliente->request('POST', '/api/v1/login/access-token', ['username' => $objetivo['username'], 'password' => $temporal['temporary_password']]);
        self::assertResponseIsSuccessful();

        self::assertSame([200, ['status' => 'success', 'message' => '2FA_RESET']], $this->pedir('POST', "/api/v1/org/usuarios/{$id}/2fa/reset", $iam));
        self::assertSame(0, (int) D::conexion()->fetchOne('SELECT "USU_2FA_Habilitado" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $objetivo['id']]));
        self::assertSame(204, $this->pedir('DELETE', "/api/v1/org/usuarios/{$id}", $iam)[0]);
        self::assertSame(0, (int) D::conexion()->fetchOne('SELECT "USU_Estado" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $objetivo['id']]));

        [, $resumen] = $this->pedir('GET', '/api/v1/org/usuarios/seguridad/resumen', $iam);
        self::assertTrue($resumen['rls_base_datos']);
        self::assertSame(['ADMIN_SEGURIDAD', 'ADMIN_TI', 'SUPER_ADMIN'], $resumen['politica']['mfa_roles_obligatorios']);
    }

    public function testUnSuperAdminPuedeDesactivarAOtroSuperAdmin(): void
    {
        // Quien desactiva es otro SUPER_ADMIN activo: nunca se queda el sistema sin ninguno
        // (la regla del último SUPER_ADMIN y la de la propia cuenta lo garantizan).
        $objetivo = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $solicitante = $this->token(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        self::assertSame(200, $this->pedir('PATCH', '/api/v1/org/usuarios/'.Ident::aTexto($objetivo['id']), $solicitante, ['USU_Estado' => false])[0]);
        self::assertSame(0, (int) D::conexion()->fetchOne('SELECT "USU_Estado" FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', ['u' => $objetivo['id']]));
    }

    public function testContextoDePersonaParaIam(): void
    {
        $sede = D::crearSede('S '.D::sufijo());
        $persona = D::crearPersona($sede);
        [$e, $contexto] = $this->pedir('GET', '/api/v1/org/personas/'.Ident::aTexto($persona).'/contexto', $this->token(D::crearUsuario(['rol' => 'ADMIN_SEGURIDAD'])));
        self::assertSame(200, $e);
        self::assertNotContains($contexto['rol_sugerido']['rol'], ['SUPER_ADMIN', 'ADMIN_SEGURIDAD'], 'Nunca se sugiere un rol privilegiado.');
        self::assertSame(['sedes' => [$sede], 'origen' => 'persona'], $contexto['alcance_sugerido']);
        self::assertSame([], $contexto['activos_vigentes'], 'ADMIN_SEGURIDAD no ve equipos.');
        self::assertMatchesRegularExpression('/^p[0-9a-f]{32}$/', (string) $contexto['username_sugerido']);
    }

    /** Una persona se registra una vez: ni su código de empleado (por país) ni su documento se repiten; el documento no se ve completo. */
    public function testIdentificadoresDePersonaUnicosYDocumentoProtegido(): void
    {
        $sede = D::crearSede('S '.D::sufijo());
        $admin = $this->token(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$sede]]));
        $dep = (int) D::conexion()->fetchOne('SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO"');
        $car = (int) D::conexion()->fetchOne('SELECT MIN("CAR_Cargo") FROM "INV_CARGO"');
        $persona = static fn (array $mas): array => ['PER_Primer_Nombre' => 'Única', 'PER_Primer_Apellido' => D::apellido(), 'SED_Sede' => $sede,
            'PER_Email_Corporativo' => 'unica.'.D::sufijo().'@pruebas.local', 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car, ...$mas];
        $codigo = 'E-'.D::sufijo();
        $numero = str_pad((string) random_int(0, 99_999_999), 8, '0', \STR_PAD_LEFT);
        $documento = ['country' => 'PE', 'number' => $numero];

        [$e, $p] = $this->pedir('POST', '/api/v1/org/personas', $admin, $persona(['PER_Employee_Code' => strtolower($codigo), 'national_id' => $documento]));
        self::assertSame([201, strtoupper($codigo), 'PE', '•••• '.substr($numero, -3)], [$e, $p['PER_Employee_Code'], $p['PER_National_Id_Country'], $p['PER_National_Id_Hint']]);
        self::assertStringNotContainsString($numero, json_encode($p, \JSON_THROW_ON_ERROR));
        $guardado = D::conexion()->fetchAssociative('SELECT * FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => Ident::aHex($p['PER_Persona'])]) ?: [];
        self::assertNotContains($numero, $guardado, 'En la base solo está cifrado.');

        self::assertSame([409, 'EMPLOYEE_CODE_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/personas', $admin, $persona(['PER_Employee_Code' => $codigo])));
        self::assertSame([409, 'NATIONAL_ID_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/personas', $admin, $persona(['national_id' => ['country' => 'pe', 'number' => ' '.$numero]])));
        self::assertSame([400, 'NATIONAL_ID_INVALID'], $this->detalle('POST', '/api/v1/org/personas', $admin, $persona(['national_id' => ['country' => 'GT', 'number' => '123']])));

        $ruta = "/api/v1/org/personas/{$p['PER_Persona']}";
        self::assertSame([200, ['national_id' => $documento]], $this->pedir('GET', "{$ruta}/documento", $admin));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'VIEW_NATIONAL_ID\' AND "AUD_Snapshot_JSON" LIKE :p', ['p' => "%{$p['PER_Persona']}%"]));
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Snapshot_JSON" LIKE :n', ['n' => "%{$numero}%"]), 'El número no queda en la bitácora.');
        foreach (['TECNICO', 'AUDITOR'] as $rol) {
            $otro = $this->token(D::crearUsuario(['rol' => $rol, 'sedes' => [$sede]]));
            self::assertSame($p['PER_National_Id_Hint'], $this->pedir('GET', $ruta, $otro)[1]['PER_National_Id_Hint'], $rol);
            self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('GET', "{$ruta}/documento", $otro), $rol);
        }
        $iam = $this->token(D::crearUsuario(['rol' => 'ADMIN_SEGURIDAD', 'global' => true]));
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('POST', '/api/v1/org/personas', $iam, $persona(['national_id' => ['country' => 'PE', 'number' => '87654321']])));

        // Cambiar otra cosa no toca el documento; null lo quita y libera el número.
        self::assertSame($p['PER_National_Id_Hint'], $this->pedir('PATCH', $ruta, $admin, ['PER_Segundo_Nombre' => 'Sola'])[1]['PER_National_Id_Hint']);
        self::assertNull($this->pedir('PATCH', $ruta, $admin, ['national_id' => null])[1]['PER_National_Id_Hint']);
        self::assertSame(201, $this->pedir('POST', '/api/v1/org/personas', $admin, $persona(['national_id' => $documento]))[0]);
    }

    /** Mejora 15: quien crea cuentas registra al empleado que falta; editarlo o darlo de baja sigue siendo de TI. */
    public function testIamCreaLaPersonaQueFaltaPeroNoLaEdita(): void
    {
        $sede = D::crearSede('S '.D::sufijo());
        $dep = (int) D::conexion()->fetchOne('SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO"');
        $car = (int) D::conexion()->fetchOne('SELECT MIN("CAR_Cargo") FROM "INV_CARGO"');
        $persona = static fn (): array => ['PER_Primer_Nombre' => 'Nueva', 'PER_Primer_Apellido' => D::apellido(), 'SED_Sede' => $sede,
            'PER_Email_Corporativo' => 'nueva.'.D::sufijo().'@pruebas.local', 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car];

        foreach (['SUPER_ADMIN', 'ADMIN_SEGURIDAD'] as $rol) {
            $token = $this->token(D::crearUsuario(['rol' => $rol, 'global' => true]));
            [$e, $p] = $this->pedir('POST', '/api/v1/org/personas', $token, $persona());
            self::assertSame(201, $e, $rol);
            self::assertSame($sede, $p['SED_Sede'], $rol);
            // Queda disponible para darle la cuenta.
            [, $disponibles] = $this->pedir('GET', '/api/v1/org/personas/disponibles', $token);
            self::assertContains($p['PER_Persona'], array_column($disponibles, 'PER_Persona'), $rol);
            self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Snapshot_JSON" LIKE :c', ['c' => '%'.$p['PER_Email_Corporativo'].'%']),
                "{$rol}: el alta queda en la bitácora.");
            self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('PATCH', "/api/v1/org/personas/{$p['PER_Persona']}", $token, ['PER_Primer_Nombre' => 'Otra']), $rol);
            self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('DELETE', "/api/v1/org/personas/{$p['PER_Persona']}", $token), $rol);
        }
        foreach (['TECNICO', 'AUDITOR', 'COMPRAS'] as $rol) {
            self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('POST', '/api/v1/org/personas', $this->token(D::crearUsuario(['rol' => $rol, 'sedes' => [$sede]])), $persona()), $rol);
        }
    }

    // ---- apoyo ---------------------------------------------------------

    /** @param array{username: string} $u */
    private function token(array $u): string
    {
        return self::servicio(Tokens::class)->crearAcceso($u['username'], 'x');
    }

    /**
     * @param array<string, mixed>|null $cuerpo
     *
     * @return array{0: int, 1: mixed}
     */
    private function pedir(string $metodo, string $ruta, string $token, ?array $cuerpo = null): array
    {
        $this->cliente->request($metodo, $ruta, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => "Bearer {$token}"],
            content: null === $cuerpo ? '' : (string) json_encode($cuerpo));
        $r = $this->cliente->getResponse();

        return [$r->getStatusCode(), json_decode((string) $r->getContent(), true)];
    }

    /**
     * @param array<string, mixed>|null $cuerpo
     *
     * @return array{0: int, 1: mixed}
     */
    private function detalle(string $metodo, string $ruta, string $token, ?array $cuerpo = null): array
    {
        [$e, $json] = $this->pedir($metodo, $ruta, $token, $cuerpo);

        return [$e, $json['detail'] ?? $json];
    }
}

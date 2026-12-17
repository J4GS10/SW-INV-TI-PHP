<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Mailpit;
use App\Tests\Soporte\PruebaApi;

/** Varias cuentas con el mismo buzón: cada una conserva su identidad, su contraseña y su segundo factor. */
final class AccountMailboxTest extends PruebaApi
{
    private const string USERS = '/api/v1/org/usuarios';
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<string, mixed>
     */
    private function adminAccount(string $email, array $changes = []): array
    {
        return [...['USU_Username' => 'adm'.D::sufijo(), 'USU_Password' => 'Zx9!kLm2Qw7r', 'USU_Rol' => 'SUPER_ADMIN', 'without_employee' => true,
            'account_name' => 'Respaldo', 'notification_email' => $email], ...$changes];
    }

    public function testAnAdministrationAccountSharesTheMailboxOfAnEmployee(): void
    {
        $employee = D::crearUsuario(['rol' => 'TECNICO']);
        $account = $this->ok(201, 'POST', self::USERS, $this->adminAccount(strtoupper($employee['correo'])), $this->root);
        self::assertSame([true, strtolower($employee['correo'])], [$account['without_employee'], $account['notification_email']]);
        self::assertStringEndsWith('@interna.invalid', $account['persona']['PER_Email_Corporativo']);

        // Con el correo compartido llega UN mensaje, con un enlace por cuenta y el nombre de cada una.
        $this->ok(202, 'POST', '/api/v1/login/password-reset/request', ['identifier' => $employee['correo']]);
        $mails = Mailpit::para($employee['correo']);
        self::assertCount(1, $mails);
        $html = (string) $mails[0]['HTML'];
        self::assertStringContainsString($employee['username'], $html);
        self::assertStringContainsString($account['USU_Username'], $html);
        self::assertSame(2, preg_match_all('~Cuenta <b>([^<]+)</b>.*?/reset-password#token=([A-Za-z0-9_-]{43})~s', $html, $m));
        $tokens = array_combine($m[1], $m[2]);

        // Cada enlace cambia solo su cuenta.
        $this->ok(204, 'POST', '/api/v1/login/password-reset/confirm', ['token' => $tokens[$account['USU_Username']], 'new_password' => 'Hq4#vRt8Mn2w']);
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "SYS_PASSWORD_HISTORIAL" h JOIN "INV_USUARIO" u ON u."USU_Usuario" = h."USU_Usuario" WHERE u."USU_Username" = :u', ['u' => $account['USU_Username']]));
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "SYS_PASSWORD_HISTORIAL" WHERE "USU_Usuario" = :u', ['u' => $employee['id']]));
        $this->ok(204, 'POST', '/api/v1/login/password-reset/confirm', ['token' => $tokens[$employee['username']], 'new_password' => 'Bn5$wXz7Kp3d']);
    }

    public function testTheUsernameAsksOnlyForItsOwnAccount(): void
    {
        $employee = D::crearUsuario(['rol' => 'TECNICO']);
        $account = $this->ok(201, 'POST', self::USERS, $this->adminAccount($employee['correo']), $this->root);
        $this->ok(202, 'POST', '/api/v1/login/password-reset/request', ['identifier' => $account['USU_Username']]);
        $html = (string) Mailpit::para($employee['correo'])[0]['HTML'];
        self::assertStringContainsString($account['USU_Username'], $html);
        self::assertStringNotContainsString($employee['username'], $html);
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "SYS_PASSWORD_RESET" WHERE "USU_Usuario" = :u', ['u' => $employee['id']]));
    }

    public function testOnlyAdministrationRolesGoWithoutEmployee(): void
    {
        $email = 'buzon'.D::sufijo().'@example.com';
        self::assertSame([400, 'ROLE_REQUIRES_EMPLOYEE'], $this->detalle('POST', self::USERS, $this->adminAccount($email, ['USU_Rol' => 'TECNICO']), $this->root));
        self::assertSame([400, 'SSO_REQUIRES_EMPLOYEE'], $this->detalle('POST', self::USERS, $this->adminAccount($email, ['USU_SSO_Habilitado' => true]), $this->root));
        $this->ok(422, 'POST', self::USERS, array_diff_key($this->adminAccount($email), ['notification_email' => true]), $this->root);
        self::assertSame(0, D::contar('SELECT COUNT(*) FROM "INV_USUARIO" WHERE "USU_Notification_Email" = :e', ['e' => $email]), 'Nada queda a medias.');

        $account = $this->ok(201, 'POST', self::USERS, $this->adminAccount($email), $this->root);
        $url = self::USERS.'/'.$account['USU_Usuario'];
        self::assertSame([400, 'ROLE_REQUIRES_EMPLOYEE'], $this->detalle('PATCH', $url, ['USU_Rol' => 'ADMIN_TI'], $this->root));
        self::assertSame([400, 'SSO_REQUIRES_EMPLOYEE'], $this->detalle('PATCH', $url, ['USU_SSO_Habilitado' => true], $this->root));
        self::assertSame([400, 'NOTIFICATION_EMAIL_REQUIRED'], $this->detalle('PATCH', $url, ['notification_email' => null], $this->root));
        self::assertSame([400, 'ACCOUNT_HAS_NO_EMPLOYEE'], $this->detalle('PATCH', $url, ['PER_Email_Corporativo' => $email], $this->root));
    }

    public function testTheRootAccountHandsItsAddressToTheEmployeeWhoOwnsIt(): void
    {
        // Como la deja la instalación: su registro tiene el correo real, marcado también como el de avisos.
        $sa = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        D::conexion()->executeStatement('UPDATE "INV_USUARIO" SET "USU_Notification_Email" = :e WHERE "USU_Usuario" = :u', ['e' => strtolower($sa['correo']), 'u' => $sa['id']]);
        $site = D::crearSede('Sede '.D::sufijo());
        $it = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$site]]));
        $job = D::conexion()->fetchAssociative('SELECT "DEP_Departamento" D, "CAR_Cargo" C FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => $sa['persona']]);
        self::assertIsArray($job);
        $job = ['DEP_Departamento' => (int) $job['D'], 'CAR_Cargo' => (int) $job['C'], 'SED_Sede' => $site];
        $person = $this->ok(201, 'POST', '/api/v1/org/personas', ['PER_Primer_Nombre' => 'Dueña', 'PER_Primer_Apellido' => D::apellido(),
            'PER_Email_Corporativo' => $sa['correo'], ...$job], $it);
        self::assertSame(strtolower($sa['correo']), $person['PER_Email_Corporativo']);

        $row = $this->ok(200, 'GET', self::USERS.'/'.Ident::aTexto($sa['id']), null, $this->root);
        self::assertSame([true, strtolower($sa['correo'])], [$row['without_employee'], $row['notification_email']], 'Sus avisos siguen llegando al mismo buzón.');
        self::assertStringEndsWith('@interna.invalid', $row['persona']['PER_Email_Corporativo']);
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'ACCOUNT_EMAIL_HANDED_OVER\' AND DBMS_LOB.INSTR("AUD_Snapshot_JSON", :e) > 0', ['e' => strtolower($sa['correo'])]));
        // Entre empleados el correo sigue siendo único.
        self::assertSame([400, 'EMAIL_ALREADY_EXISTS'], $this->detalle('POST', '/api/v1/org/personas', ['PER_Primer_Nombre' => 'Otra', 'PER_Primer_Apellido' => D::apellido(),
            'PER_Email_Corporativo' => $sa['correo'], ...$job], $it));
    }

    public function testTheSharedMailboxIsNeverBothFactors(): void
    {
        $sa = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $token = $this->tokenDe($sa);
        self::assertTrue($this->ok(200, 'GET', '/api/v1/me/2fa', null, $token)['email_allowed']);
        D::conexion()->executeStatement('UPDATE "INV_USUARIO" SET "USU_Notification_Email" = :e WHERE "USU_Usuario" = :u', ['e' => strtolower($sa['correo']), 'u' => $sa['id']]);
        self::assertFalse($this->ok(200, 'GET', '/api/v1/me/2fa', null, $token)['email_allowed']);
        self::assertSame([403, '2FA_APP_REQUIRED_FOR_THIS_ACCOUNT'], $this->detalle('POST', '/api/v1/me/2fa/email/setup', [], $token));
    }

    public function testAnyAccountMayReceiveItsMessagesElsewhereAndItsOwnPendingLinksStopWorking(): void
    {
        $employee = D::crearUsuario(['rol' => 'TECNICO', 'global' => true]);
        $this->ok(202, 'POST', '/api/v1/login/password-reset/request', ['identifier' => $employee['username']]);
        $other = 'otro'.D::sufijo().'@example.com';
        $url = self::USERS.'/'.Ident::aTexto($employee['id']);
        self::assertSame($other, $this->ok(200, 'PATCH', $url, ['notification_email' => $other], $this->root)['notification_email']);
        preg_match('~#token=([A-Za-z0-9_-]{43})~', (string) Mailpit::para($employee['correo'])[0]['HTML'], $m);
        self::assertSame([400, 'INVALID_OR_EXPIRED_RESET_TOKEN'], $this->detalle('POST', '/api/v1/login/password-reset/confirm', ['token' => $m[1] ?? '', 'new_password' => 'Hq4#vRt8Mn2w']));
        // El mismo del empleado equivale a no tener uno propio.
        $row = $this->ok(200, 'PATCH', $url, ['notification_email' => $employee['correo']], $this->root);
        self::assertSame([null, false], [$row['notification_email'], $row['without_employee']]);
    }

    public function testTheAdministratorMovesItsOwnMessagesWithItsPassword(): void
    {
        $sa = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $token = $this->tokenDe($sa);
        $other = 'nuevo'.D::sufijo().'@example.com';
        $url = '/api/v1/me/notification-email';
        self::assertSame([400, 'INCORRECT_CURRENT_PASSWORD'], $this->detalle('PUT', $url, ['email' => $other, 'current_password' => 'mala'], $token));
        $this->ok(204, 'PUT', $url, ['email' => $other, 'current_password' => D::PASSWORD], $token);
        self::assertSame(['email' => $other], $this->ok(200, 'GET', $url, null, $token));
        // El buzón anterior se entera: es donde lo vería su dueño si no fue él.
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "SYS_EMAIL_OUTBOX" WHERE "EOB_Plantilla" = \'correo_de_avisos\' AND DBMS_LOB.INSTR("EOB_Para", :c) > 0', ['c' => $sa['correo']]));
        $this->ok(403, 'GET', $url, null, $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI'])));
    }
}

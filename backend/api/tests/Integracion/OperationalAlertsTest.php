<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\BackupReplica\Infrastructure\FileReplicaStore;
use App\Correo\CorreoEnCola;
use App\Correo\Notificador;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Operations\HealthChecks;
use App\Operations\OperationalAlerts;
use App\Operations\Infrastructure\FileResourceReadingStore;
use App\Operations\ResourceReading;
use App\Operations\SystemResources;
use App\Organizacion\TestAccountsRetirement;
use App\Tareas\RevisionOperativa;
use App\Repositorio\GobiernoRepositorio;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/** A problem opens once, warns someone, reminds daily and leaves a record when it closes. */
final class OperationalAlertsTest extends PruebaApi
{
    private string $backups;
    private string $replicaDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backups = sys_get_temp_dir().'/alertas_'.D::sufijo();
        mkdir($this->backups);
        $this->replicaDir = $this->backups.'_replica';
        mkdir($this->replicaDir);
        // Two IT administrators able to sign in: IT_ADMIN_SINGLE stays out of the other tests' counts.
        D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]);
        D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]);
        D::conexion()->executeStatement('DELETE FROM SYS_OPERATIONAL_ALERT');
        D::conexion()->executeStatement('DELETE FROM "SYS_EMAIL_OUTBOX" WHERE "EOB_Estado" IN (:a, :b)', ['a' => CorreoEnCola::PENDIENTE, 'b' => CorreoEnCola::FALLIDO]);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->backups.'/*') ?: []);
        rmdir($this->backups);
        array_map('unlink', glob($this->replicaDir.'/*') ?: []);
        rmdir($this->replicaDir);
        parent::tearDown();
    }

    private function alerts(string $replica = '1'): OperationalAlerts
    {
        $container = static::getContainer();

        $data = new \App\Repositorio\OperationsOracle(D::conexion());

        return new OperationalAlerts($data, new HealthChecks($data, new SystemResources($data, new FileReplicaStore($this->replicaDir, ''), $this->backups, $replica)), self::servicio(Notificador::class), self::servicio(GobiernoRepositorio::class), self::servicio(Transaccion::class));
    }

    private function backupAged(int $hours): void
    {
        touch($this->backups.'/inventario_'.D::sufijo().'.dmp', time() - $hours * 3600);
    }

    private function audit(string $action): int
    {
        return D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = :a', ['a' => $action]);
    }

    public function testFewerThanTwoItAdministratorsIsAProblemBecauseNobodyApprovesTheirOwnRequest(): void
    {
        $this->backupAged(0);
        $c = D::conexion();
        $active = $c->fetchFirstColumn('SELECT "USU_Usuario" FROM "INV_USUARIO" WHERE "USU_Rol" = \'ADMIN_TI\' AND "USU_Estado" = 1');
        self::assertGreaterThanOrEqual(2, \count($active));
        $alerts = $this->alerts();
        self::assertSame(0, $alerts->evaluate()['open'], 'Two administrators: nothing to say.');
        try {
            // Whoever has the additional function approves as well: it is not this test's case.
            $c->executeStatement("DELETE FROM SEC_ACCOUNT_FUNCTION WHERE AFN_FUNCTION = 'APPROVE_REQUESTS'");
            // Only one left able to sign in: the rest are deactivated or locked by the system administrator.
            $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Estado" = 0 WHERE "USU_Rol" = \'ADMIN_TI\' AND "USU_Usuario" NOT IN (:a, :b)', ['a' => $active[0], 'b' => $active[1]]);
            $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Bloqueo_Admin_Motivo" = \'Prueba\' WHERE "USU_Usuario" = :b', ['b' => $active[1]]);
            self::assertSame(['open' => 1, 'notified' => 0, 'resolved' => 0], $alerts->evaluate(), 'It waits an hour before writing to anyone.');
            self::assertSame([OperationalAlerts::IT_ADMIN_SINGLE, 1], [$alerts->open()[0]['code'], $alerts->open()[0]['detail']['administrators']]);
            $c->executeStatement("UPDATE SYS_OPERATIONAL_ALERT SET ALR_FIRST_SEEN = ALR_FIRST_SEEN - INTERVAL '2' HOUR");
            self::assertSame(1, $alerts->evaluate()['notified']);
        } finally {
            $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Bloqueo_Admin_Motivo" = NULL WHERE "USU_Usuario" = :b', ['b' => $active[1]]);
            foreach (\array_slice($active, 2) as $id) {
                $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Estado" = 1 WHERE "USU_Usuario" = :id', ['id' => $id]);
            }
        }
        self::assertSame(['open' => 0, 'notified' => 0, 'resolved' => 1], $alerts->evaluate());
    }

    public function testAStaleBackupWarnsOnceAndClosesWhenARecentOneAppears(): void
    {
        $this->backupAged(10);
        $opened = $this->audit('ALERT_OPENED');
        $closed = $this->audit('ALERT_RESOLVED');
        $alerts = $this->alerts();

        self::assertSame(['open' => 1, 'notified' => 1, 'resolved' => 0], $alerts->evaluate());
        self::assertSame(1, $this->audit('ALERT_OPENED') - $opened);
        self::assertSame(OperationalAlerts::BACKUP_STALE, $alerts->open()[0]['code']);
        self::assertSame(10, $alerts->open()[0]['detail']['hours']);

        self::assertSame(0, $alerts->evaluate()['notified'], 'The same problem does not write again the same day.');

        D::conexion()->executeStatement("UPDATE SYS_OPERATIONAL_ALERT SET ALR_LAST_NOTIFIED = ALR_LAST_NOTIFIED - INTERVAL '25' HOUR");
        self::assertSame(1, $alerts->evaluate()['notified'], 'While it lasts it reminds once a day.');

        $this->backupAged(0);
        self::assertSame(['open' => 0, 'notified' => 0, 'resolved' => 1], $alerts->evaluate());
        self::assertSame([], $alerts->open());
        self::assertSame(1, $this->audit('ALERT_RESOLVED') - $closed);

        // It comes back: it warns again. No backup at all is a problem too.
        array_map('unlink', glob($this->backups.'/*') ?: []);
        self::assertSame(1, $alerts->evaluate()['notified']);
        self::assertSame(-1, $alerts->open()[0]['detail']['hours']);
    }

    public function testBackupsOnlyOnThisMachineAreReported(): void
    {
        $this->backupAged(0);
        $alerts = $this->alerts('');
        $alerts->evaluate();
        self::assertSame([OperationalAlerts::BACKUP_NO_REPLICA], array_column($alerts->open(), 'code'));
    }

    public function testASecondCopyThatIsNotBeingMadeIsReported(): void
    {
        $this->backupAged(0);
        $alerts = $this->alerts();
        $this->replicaSays("latido\t".time()."\ncarpeta\tok\t".time()."\t-");
        self::assertSame(0, $alerts->evaluate()['open']);

        $this->replicaSays("latido\t".time()."\npantalla\tfalla\t0\tUNREACHABLE");
        $alerts->evaluate();
        self::assertSame([OperationalAlerts::BACKUP_REPLICA_FAILING], array_column($alerts->open(), 'code'));

        $this->replicaSays("latido\t".time()."\npantalla\tok\t".time()."\t-");
        self::assertSame(0, $alerts->evaluate()['open']);

        $this->replicaSays("latido\t".(time() - 3600)."\ncarpeta\tok\t1\t-");
        $alerts->evaluate();
        self::assertSame([OperationalAlerts::BACKUP_REPLICA_FAILING], array_column($alerts->open(), 'code'), 'The service stopped.');
    }

    private function replicaSays(string $report): void
    {
        file_put_contents($this->replicaDir.'/estado', $report."\n");
    }

    public function testTestAccountsAreReportedAndRetiredOnlyIfSomeoneElseAdministersTheSystem(): void
    {
        $this->backupAged(0);
        $c = D::conexion();
        $shared = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $c->executeStatement('UPDATE "INV_PERSONA" SET "PER_Email_Corporativo" = :e WHERE "PER_Persona" = :p', ['e' => $shared['username'].'@pruebas.local', 'p' => $shared['persona']]);
        $token = $this->tokenDe($shared);
        $active = static fn (): int => D::contar('SELECT "USU_Estado" FROM "INV_USUARIO" WHERE "USU_Usuario" = :id', ['id' => $shared['id']]);
        $alerts = $this->alerts();
        $alerts->evaluate();
        self::assertSame([OperationalAlerts::TEST_ACCOUNTS_ACTIVE], array_column($alerts->open(), 'code'));

        $retirement = self::servicio(TestAccountsRetirement::class);
        $others = $c->fetchFirstColumn('SELECT "USU_Usuario" FROM "INV_USUARIO" WHERE "USU_Rol" = \'SUPER_ADMIN\' AND "USU_Estado" = 1 AND "USU_Debe_Cambiar_Password" = 0 AND "USU_Usuario" <> :id', ['id' => $shared['id']]);
        try {
            foreach ($others as $id) {
                $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Debe_Cambiar_Password" = 1 WHERE "USU_Usuario" = :id', ['id' => $id]);
            }
            $refusal = null;
            try {
                $retirement->retire('Responsable');
            } catch (ErrorDominio $e) {
                $refusal = $e->detalle;
            }
            self::assertSame('NO_OTHER_SUPER_ADMIN', $refusal);
            self::assertSame(1, $active(), 'A root account with its temporary password does not count, and nothing changed.');
        } finally {
            foreach ($others as $id) {
                $c->executeStatement('UPDATE "INV_USUARIO" SET "USU_Debe_Cambiar_Password" = 0 WHERE "USU_Usuario" = :id', ['id' => $id]);
            }
        }

        D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $audited = $this->audit('TEST_ACCOUNTS_RETIRED');
        self::assertSame([$shared['username']], $retirement->retire('Responsable')['retired'], 'Only the test accounts: the others keep working.');
        self::assertSame([0, 1], [$active(), $this->audit('TEST_ACCOUNTS_RETIRED') - $audited]);
        [$status, $body] = $this->pedir('GET', '/api/v1/me', token: $token);
        self::assertSame([403, 'INACTIVE_USER'], [$status, $body['detail']], 'Its open session stops working at once.');
        self::assertSame([], $retirement->retire('Responsable')['retired']);
        self::assertSame(1, $alerts->evaluate()['resolved']);
    }

    public function testAFailedEmailIsAProblem(): void
    {
        $this->backupAged(0);
        $alerts = $this->alerts();
        D::conexion()->executeStatement('INSERT INTO "SYS_EMAIL_OUTBOX" ("EOB_Id", "EOB_Plantilla", "EOB_Asunto", "EOB_Html", "EOB_Para", "EOB_Cc_Admins", "EOB_Resolver", "EOB_Estado", "EOB_Intentos", "EOB_Proximo_Intento") '
            ."VALUES (LOWER(RAWTOHEX(SYS_GUID())), 'x', 'x', 'x', '[]', 0, 0, :failed, 7, SYSTIMESTAMP)", ['failed' => CorreoEnCola::FALLIDO]);
        $alerts->evaluate();
        self::assertContains(OperationalAlerts::EMAIL_QUEUE_STUCK, array_column($alerts->open(), 'code'));
    }

    public function testTheReviewLeavesTheReadingThatOnlyTheSystemAdministratorSees(): void
    {
        $this->backupAged(1);
        $data = new \App\Repositorio\OperationsOracle(D::conexion());
        $file = \dirname(__DIR__, 2).'/var/ha/recursos.json';
        try {
            (new RevisionOperativa($this->alerts(), new SystemResources($data, new FileReplicaStore($this->replicaDir, ''), $this->backups, '1'), new FileResourceReadingStore(null, \dirname($file))))->ejecutar();

            [$status, $view] = $this->pedir('GET', '/api/v1/gov/system-status', token: $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN'])));
            self::assertSame(200, $status);
            self::assertSame([true, 1, true], [$view['reading']['backups_here'], $view['reading']['backups'], $view['reading']['replica_configured']]);
            self::assertEqualsWithDelta(time() - 3600, $view['reading']['last_backup_at'], 60);
            self::assertGreaterThan(1_000_000, $view['reading']['database_bytes'], 'The size comes from Oracle, through the package the application may run.');
            self::assertLessThan(ResourceReading::DATABASE_LIMIT_BYTES, $view['reading']['database_bytes']);
            self::assertStringNotContainsString($this->backups, (string) json_encode($view), 'No server paths.');

            foreach (['ADMIN_TI', 'ADMIN_SEGURIDAD', 'AUDITOR'] as $role) {
                self::assertSame(403, $this->pedir('GET', '/api/v1/gov/system-status', token: $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true])))[0], $role);
            }
        } finally {
            @unlink($file);
        }
    }

    public function testOnlyWhoKeepsTheSystemRunningSeesThem(): void
    {
        $system = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        $technician = $this->tokenDe(D::crearUsuario(['rol' => 'TECNICO', 'sedes' => [D::crearSede('Alerta '.D::sufijo())]]));
        self::assertSame(200, $this->pedir('GET', '/api/v1/gov/alerts', token: $system)[0]);
        self::assertSame(403, $this->pedir('GET', '/api/v1/gov/alerts', token: $technician)[0]);
    }
}

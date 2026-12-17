<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/**
 * The network destination of the backups: only the system administrator, with their password, and the secret never
 * comes back. The service that tries it is simulated with its files (herramientas/qa/replica.sh proves the real one).
 */
final class BackupDestinationTest extends PruebaApi
{
    private const string PATH = '/api/v1/gov/backup-destination';
    private const string SECRET = 'Secreto-Del-NAS-1';
    private const array SFTP = ['type' => 'sftp', 'host' => '203.0.113.10', 'port' => 22, 'user' => 'respaldo', 'secret' => self::SECRET, 'path' => 'inventario'];
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = \dirname(__DIR__, 2).'/var/replica';
        is_dir($this->dir) || mkdir($this->dir, 0o755, true);
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    public function testOnlyTheSystemAdministratorWithTheirPassword(): void
    {
        $change = ['destination' => self::SFTP, 'password' => D::PASSWORD];
        foreach (['ADMIN_TI', 'ADMIN_SEGURIDAD', 'AUDITOR', 'TECNICO'] as $role) {
            $token = $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true]));
            self::assertSame(403, $this->pedir('GET', self::PATH, token: $token)[0], $role);
            self::assertSame(403, $this->pedir('PUT', self::PATH, $change, $token)[0], $role);
            self::assertSame(403, $this->pedir('DELETE', self::PATH, ['password' => D::PASSWORD], $token)[0], $role);
        }
        $this->alive();
        $token = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        self::assertSame([400, 'INCORRECT_CURRENT_PASSWORD'], $this->detalle('PUT', self::PATH, [...$change, 'password' => 'mala'], $token));
        self::assertSame([400, 'INCORRECT_CURRENT_PASSWORD'], $this->detalle('DELETE', self::PATH, ['password' => 'mala'], $token));
        self::assertFileDoesNotExist($this->dir.'/pendiente');
    }

    public function testADestinationIsAskedForTriedAndRemoved(): void
    {
        $admin = D::crearUsuario(['rol' => 'SUPER_ADMIN']);
        $token = $this->tokenDe($admin);
        $change = ['destination' => self::SFTP, 'password' => D::PASSWORD];
        self::assertSame([409, 'REPLICA_SERVICE_UNAVAILABLE'], $this->detalle('PUT', self::PATH, $change, $token));

        $this->alive();
        $view = $this->ok(202, 'PUT', self::PATH, $change, $token);
        self::assertSame([true, null], [$view['request']['pending'], $view['network']]);
        self::assertSame(0o600, fileperms($this->dir.'/pendiente') & 0o777);

        rename($this->dir.'/pendiente', $this->dir.'/destino'); // the service accepts it
        $view = $this->ok(200, 'GET', self::PATH, token: $token);
        self::assertEquals(['type' => 'sftp', 'host' => '203.0.113.10', 'port' => 22, 'user' => 'respaldo', 'path' => 'inventario'], $view['network']['destination']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($view));
        self::assertSame('starting', $this->ok(200, 'GET', '/api/v1/gov/system-status', token: $token)['replica']);

        self::assertNull($this->ok(200, 'DELETE', self::PATH, ['password' => D::PASSWORD], $token)['network']);
        self::assertFileDoesNotExist($this->dir.'/destino');

        $rows = D::conexion()->fetchAllAssociative('SELECT "AUD_Accion" AS ACCION, "AUD_Snapshot_JSON" AS DETALLES FROM "INV_AUDITORIA_SISTEMA" WHERE "USU_Usuario" = :u', ['u' => $admin['id']]);
        $audit = implode("\n", array_map(static fn (array $row): string => implode(' ', array_map(strval(...), $row)), $rows));
        self::assertStringContainsString('BACKUP_DESTINATION_CHANGED', $audit);
        self::assertStringContainsString('BACKUP_DESTINATION_REMOVED', $audit);
        self::assertStringNotContainsString(self::SECRET, $audit);
    }

    public function testBadDataAndTheServicesOfTheSystemAreRefused(): void
    {
        $this->alive();
        $token = $this->tokenDe(D::crearUsuario(['rol' => 'SUPER_ADMIN']));
        $with = static fn (array $change): array => ['destination' => [...self::SFTP, ...$change], 'password' => D::PASSWORD];
        [$status, $answer] = $this->pedir('PUT', self::PATH, $with(['host' => 'a b']), $token);
        self::assertSame(422, $status);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($answer), 'The password is not repeated back.');
        self::assertSame(422, $this->pedir('PUT', self::PATH, $with(['type' => 'local']), $token)[0]);
        self::assertSame(422, $this->pedir('PUT', self::PATH, ['password' => D::PASSWORD], $token)[0]);
        self::assertSame([400, 'INTEGRATION_HOST_NOT_ALLOWED'], $this->detalle('PUT', self::PATH, $with(['host' => 'oracle']), $token));
        self::assertFileDoesNotExist($this->dir.'/pendiente');
    }

    private function alive(): void
    {
        file_put_contents($this->dir.'/estado', "latido\t".time()."\n");
    }

    private function clean(): void
    {
        foreach (['pendiente', 'destino', 'resultado', 'estado', 'huella', 'known_hosts'] as $f) {
            @unlink("{$this->dir}/{$f}");
        }
    }
}

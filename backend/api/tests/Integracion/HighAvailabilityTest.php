<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/**
 * Configuración → Alta disponibilidad: solo el administrador del sistema la ve y la cambia, cada
 * cambio pide su contraseña y queda auditado, y sin agente no se acepta (nada lo aplicaría).
 * El agente se simula con su archivo de estado en var/ha (deploy/ha/agente.sh).
 */
final class HighAvailabilityTest extends PruebaApi
{
    private const string RUTA = '/api/v1/gov/ha';
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = \dirname(__DIR__, 2).'/var/ha';
        is_dir($this->dir) || mkdir($this->dir, 0o755, true);
        $this->limpiar();
    }

    protected function tearDown(): void
    {
        $this->limpiar();
        parent::tearDown();
    }

    public function testSoloElAdministradorDelSistemaConContrasenaYConAgente(): void
    {
        $admin = D::crearUsuario(['rol' => 'SUPER_ADMIN', 'global' => true]);
        $token = $this->tokenDe($admin);
        $otro = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true]));

        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('GET', self::RUTA, token: $otro));
        self::assertSame([403, 'NOT_ENOUGH_PERMISSIONS'], $this->detalle('POST', self::RUTA, ['copies' => 2, 'password' => D::PASSWORD], $otro));

        $vista = $this->ok(200, 'GET', self::RUTA, token: $token);
        self::assertFalse($vista['agent']['alive']);
        self::assertSame(1, $vista['copies']);

        self::assertSame(422, $this->pedir('POST', self::RUTA, ['copies' => 9, 'password' => D::PASSWORD], $token)[0]);
        self::assertSame([400, 'INCORRECT_CURRENT_PASSWORD'], $this->detalle('POST', self::RUTA, ['copies' => 2, 'password' => 'mala'], $token));
        self::assertSame([409, 'HA_AGENT_UNAVAILABLE'], $this->detalle('POST', self::RUTA, ['copies' => 2, 'password' => D::PASSWORD], $token));

        // Con el agente vivo en un equipo de 8 GB caben dos copias, no tres.
        file_put_contents($this->dir.'/estado', "latido\t".time()."\nequipo\t4\t".(8 * 1_073_741_824)."\n");
        self::assertSame([409, 'HA_NOT_ENOUGH_RESOURCES'], $this->detalle('POST', self::RUTA, ['copies' => 3, 'password' => D::PASSWORD], $token));
        $vista = $this->ok(202, 'POST', self::RUTA, ['copies' => 2, 'password' => D::PASSWORD], $token);
        self::assertSame([2, true, 2], [$vista['copies'], $vista['pending'], $vista['host']['max_copies']]);
        self::assertMatchesRegularExpression('/^copias=2 pedido=[0-9a-f-]{36}$/', trim((string) file_get_contents($this->dir.'/deseado')));
        self::assertSame(1, D::contar('SELECT COUNT(*) FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'HA_PLAN_CHANGED\' AND "USU_Usuario" = :u',
            ['u' => $admin['id']]));
    }

    private function limpiar(): void
    {
        foreach (['deseado', 'aplicado', 'estado'] as $f) {
            @unlink("{$this->dir}/{$f}");
        }
    }
}

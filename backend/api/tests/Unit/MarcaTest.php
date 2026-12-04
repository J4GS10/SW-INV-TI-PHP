<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Config\Ajustes;
use App\Dominio\Marca;
use App\Seguridad\PalabrasDeLaOrganizacion;
use App\Seguridad\PoliticaContrasenas;
use PHPUnit\Framework\TestCase;

/** The brand the SUPER_ADMIN configures: emails, subjects, the authenticator entry and passwords take it, never a fixed name. */
final class MarcaTest extends TestCase
{
    public function testSinConfigurarFirmaConElNombrePorDefecto(): void
    {
        $marca = new Marca(null, '   ');

        self::assertSame('Inventario TI', $marca->firma());
        self::assertSame('[Inventario TI]', $marca->prefijoAsunto());
        self::assertSame('Inventario TI', $marca->emisorMfa());
    }

    public function testFirmaConElSistemaYLaEmpresaConfigurados(): void
    {
        $marca = new Marca('Control de Activos', 'Empresa Ejemplo S.A.');

        self::assertSame('Control de Activos · Empresa Ejemplo S.A.', $marca->firma());
        self::assertSame('[Control de Activos]', $marca->prefijoAsunto());
        self::assertSame('Control de Activos Empresa Ejemplo S.A.', $marca->emisorMfa());
    }

    public function testUnNombreNuncaRompeUnaCabeceraNiLaUriDelAutenticador(): void
    {
        $marca = new Marca("Activos\r\nBcc: x@y.z", 'ACME: TI');

        self::assertSame('[Activos Bcc: x@y.z]', $marca->prefijoAsunto(), 'Una sola línea.');
        self::assertStringNotContainsString(':', $marca->emisorMfa(), 'Los dos puntos separan emisor y cuenta en otpauth.');
    }

    public function testLasPalabrasDeLaMarcaNoSirvenComoContrasena(): void
    {
        $marca = new Marca('Inventario TI', 'Kowalski & Hijos');
        self::assertSame(['inventario', 'kowalski', 'hijos'], $marca->palabras());

        $organizacion = new readonly class($marca) implements PalabrasDeLaOrganizacion {
            public function __construct(private Marca $marca)
            {
            }

            public function palabras(): array
            {
                return $this->marca->palabras();
            }
        };
        $ajustes = Ajustes::desdeEntorno(['SECRET_KEY' => str_repeat('k', 40)]);

        self::assertSame(['contains_blocked_word'], (new PoliticaContrasenas($ajustes, $organizacion))->errores('Kowalski2026A'));
        self::assertSame([], (new PoliticaContrasenas($ajustes))->errores('Kowalski2026A'), 'Sin marca, el apellido no es palabra bloqueada.');
    }
}

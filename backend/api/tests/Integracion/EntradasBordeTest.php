<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;

/**
 * Casos de borde de la entrada en los módulos con más campos (plan de mejoras, punto 5): fechas futuras,
 * montos negativos, textos justo en el límite y uno más, Unicode y campos con solo espacios.
 * Lo inválido responde 422 señalando el campo; lo que está en el límite se acepta.
 */
final class EntradasBordeTest extends PruebaApi
{
    private int $sede;
    private int $tipo;
    private int $modelo;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        $this->sede = D::crearSede('Borde '.D::sufijo());
        $this->tipo = I::tipo('COMPUTO');
        $this->modelo = I::modelo($this->tipo);
        $this->token = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->sede]]));
    }

    /**
     * Campos señalados por un 422 de validación.
     *
     * @param array<string, mixed> $cuerpo
     *
     * @return list<string>
     */
    private function rechazados(string $ruta, array $cuerpo): array
    {
        [$estado, $r] = $this->pedir('POST', $ruta, $cuerpo);
        self::assertSame(422, $estado, "{$ruta}: ".json_encode($r, \JSON_UNESCAPED_UNICODE));

        return array_values(array_map(static fn (array $e): string => (string) end($e['loc']), \is_array($r) ? ($r['errors'] ?? []) : []));
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function activo(array $extra = []): array
    {
        return ['ACT_Serie_Fabricante' => 'BRD-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $this->modelo,
            'TAC_Tipo_Activo' => $this->tipo, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->sede, ...$extra];
    }

    public function testActivosFechasMontosLimitesYUnicode(): void
    {
        // El servidor tolera un día (zonas horarias de quien registra): futura es pasado mañana.
        $manana = (new \DateTimeImmutable('+2 days'))->format('Y-m-d');
        self::assertContains('ACT_Fecha_Compra', $this->rechazados('/api/v1/core/activos', $this->activo(['ACT_Fecha_Compra' => $manana])));
        self::assertContains('ACT_Costo', $this->rechazados('/api/v1/core/activos', $this->activo(['ACT_Costo' => -1])));
        self::assertContains('ACT_Costo', $this->rechazados('/api/v1/core/activos', $this->activo(['ACT_Costo' => '10.999'])));
        self::assertContains('ACT_Serie_Fabricante', $this->rechazados('/api/v1/core/activos', $this->activo(['ACT_Serie_Fabricante' => '    '])));
        self::assertContains('ACT_Serie_Fabricante', $this->rechazados('/api/v1/core/activos', $this->activo(['ACT_Serie_Fabricante' => str_repeat('S', 101)])));
        self::assertContains('ACT_Serie_Fabricante', $this->rechazados('/api/v1/core/activos', $this->activo(['ACT_Serie_Fabricante' => '<script>'])));

        // En el límite y con letras de otros idiomas, sí.
        $serie = 'Ñ'.substr(D::sufijo(), 0, 6).str_repeat('Ä', 93);
        self::assertSame(100, mb_strlen($serie));
        $creado = $this->ok(201, 'POST', '/api/v1/core/activos', $this->activo(['ACT_Serie_Fabricante' => $serie, 'ACT_Costo' => '0.00']));
        self::assertSame(mb_strtoupper($serie), $creado['ACT_Serie_Fabricante']);
    }

    public function testPersonasYProveedoresEspaciosLimitesYUnicode(): void
    {
        $dep = (int) D::conexion()->fetchOne('SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO"');
        $car = (int) D::conexion()->fetchOne('SELECT MIN("CAR_Cargo") FROM "INV_CARGO"');
        $persona = static fn (array $extra): array => ['PER_Primer_Nombre' => 'Zoë', 'PER_Primer_Apellido' => 'Ñúñez',
            'PER_Email_Corporativo' => 'borde.'.D::sufijo().'@pruebas.local', 'DEP_Departamento' => $dep, 'CAR_Cargo' => $car, ...$extra];

        self::assertContains('PER_Primer_Nombre', $this->rechazados('/api/v1/org/personas', $persona(['PER_Primer_Nombre' => '   '])));
        self::assertContains('PER_Primer_Nombre', $this->rechazados('/api/v1/org/personas', $persona(['PER_Primer_Nombre' => 'Ana😀'])));
        self::assertContains('PER_Primer_Apellido', $this->rechazados('/api/v1/org/personas', $persona(['PER_Primer_Apellido' => str_repeat('a', 51)])));
        self::assertContains('PER_Email_Corporativo', $this->rechazados('/api/v1/org/personas', $persona(['PER_Email_Corporativo' => 'sin-arroba'])));
        $creada = $this->ok(201, 'POST', '/api/v1/org/personas', $persona(['PER_Segundo_Apellido' => str_repeat('é', 50)]));
        self::assertSame(['Zoë', 'Ñúñez'], [$creada['PER_Primer_Nombre'], $creada['PER_Primer_Apellido']]);

        self::assertContains('PRV_Nombre', $this->rechazados('/api/v1/compras/proveedores', ['PRV_Nombre' => '  ']));
        self::assertContains('PRV_Nombre', $this->rechazados('/api/v1/compras/proveedores', ['PRV_Nombre' => str_repeat('p', 151)]));
        $this->ok(201, 'POST', '/api/v1/compras/proveedores', ['PRV_Nombre' => 'Provée '.D::sufijo().str_repeat('o', 120)]);
    }

    public function testConsumiblesSinNegativosNiNombresVacios(): void
    {
        $base = ['CON_Nombre' => 'Tóner borde '.D::sufijo(), 'CON_Unidad' => 'unidad', 'SED_Sede' => $this->sede, 'CON_Stock_Actual' => 0];
        self::assertContains('CON_Stock_Minimo', $this->rechazados('/api/v1/consumibles', [...$base, 'CON_Stock_Minimo' => -1]));
        self::assertContains('CON_Stock_Actual', $this->rechazados('/api/v1/consumibles', [...$base, 'CON_Stock_Actual' => -5]));
        self::assertContains('CON_Nombre', $this->rechazados('/api/v1/consumibles', [...$base, 'CON_Nombre' => ' ']));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Dominio\Ident;
use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\Inventario as I;
use App\Tests\Soporte\PruebaApi;
use Doctrine\DBAL\Schema\Schema;
use Migraciones\Version20261221000000;
use Psr\Log\NullLogger;

/**
 * Todo equipo tiene dónde está: entra a la bodega de su sede y vuelve a ella (App\Ubicacion\Bodegas); el de uso
 * general tiene responsable; la migración ubica en la bodega a los que habían quedado sin área.
 */
final class BodegasTest extends PruebaApi
{
    private int $sede;
    private int $tipo;
    private int $modelo;
    private string $persona;

    protected function setUp(): void
    {
        parent::setUp();
        I::estados();
        if (0 === D::contar('SELECT COUNT(*) FROM "INV_TIPO_MOVIMIENTO" WHERE "TMO_Nombre" = :n', ['n' => 'Asignación'])) {
            D::conexion()->executeStatement('INSERT INTO "INV_TIPO_MOVIMIENTO" ("TMO_Nombre") VALUES (:n)', ['n' => 'Asignación']);
        }
        // Sede nueva, sin edificios: la primera alta le crea su bodega.
        $this->sede = D::crearSede('Sede B '.D::sufijo());
        $this->tipo = I::tipo('COMPUTO');
        $this->modelo = I::modelo($this->tipo);
        $this->persona = D::crearPersona($this->sede, 'Ana');
        $this->token = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->sede]]));
    }

    /** @param array<string, mixed> $extra */
    private function alta(array $extra = []): string
    {
        return $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'BO-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01',
            'MOD_Modelo' => $this->modelo, 'TAC_Tipo_Activo' => $this->tipo, 'EOP_Estado_Operativo' => I::estado('En Bodega'), 'SED_Sede' => $this->sede, ...$extra])['ACT_Activo'];
    }

    private function area(string $activo): ?int
    {
        $a = D::conexion()->fetchOne('SELECT "ARE_Area_Ubicacion" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($activo)]);

        return null === $a || false === $a ? null : (int) $a;
    }

    private function bodegaDeSede(): int
    {
        return (int) D::conexion()->fetchOne('SELECT MIN(a."ARE_Area") FROM "INV_AREA" a JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" '
            .'JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" '
            ."WHERE t.\"TAR_Codigo\" = 'BODEGA' AND e.\"SED_Sede\" = :s", ['s' => $this->sede]);
    }

    private function hacerBodega(int $area): void
    {
        D::conexion()->executeStatement("UPDATE \"INV_AREA\" SET \"TAR_Tipo_Area\" = (SELECT \"TAR_Tipo_Area\" FROM \"INV_TIPO_AREA\" WHERE \"TAR_Codigo\" = 'BODEGA') "
            .'WHERE "ARE_Area" = :a', ['a' => $area]);
    }

    public function testElAltaEntraALaBodegaDeSuSedeYLaCreaSiFalta(): void
    {
        $primero = $this->alta();
        $bodega = $this->bodegaDeSede();
        self::assertGreaterThan(0, $bodega, 'La sede sin edificios recibe su «Bodega de TI».');
        self::assertSame($bodega, $this->area($primero));
        self::assertSame(['Bodega de TI', 'Edificio principal'], (D::conexion()->fetchNumeric('SELECT a."ARE_Nombre", e."EDI_Nombre" FROM "INV_AREA" a '
            .'JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" WHERE a."ARE_Area" = :a', ['a' => $bodega]) ?: []));
        self::assertSame($bodega, $this->area($this->alta()), 'La segunda alta usa la misma bodega: no crea otra.');
        self::assertSame(1, D::contar("SELECT COUNT(*) FROM \"INV_AUDITORIA_SISTEMA\" WHERE \"AUD_Entidad_Afectada\" = 'INV_AREA' AND \"AUD_Snapshot_JSON\" LIKE :b",
            ['b' => '%"ARE_Area":'.$bodega.',%']), 'La bodega creada queda en la auditoría.');
        self::assertSame($bodega, (int) D::conexion()->fetchOne("SELECT \"KDX_Destino_Area\" FROM \"INV_KARDEX\" WHERE \"KDX_Tipo\" = 'ALTA' AND \"ACT_Activo\" = :a",
            ['a' => Ident::aHex($primero)]), 'El kardex dice en qué bodega entró.');

        // Otra bodega de la misma sede, elegida: se respeta. Un área común o la bodega de otra sede, no.
        $segunda = I::area($this->sede);
        $this->hacerBodega($segunda);
        self::assertSame($segunda, $this->area($this->alta(['ARE_Area_Ubicacion' => $segunda])));
        $oficina = I::area($this->sede);
        self::assertSame([400, 'AREA_IS_NOT_A_WAREHOUSE'], $this->detalle('POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'BO-'.D::sufijo(),
            'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $this->modelo, 'TAC_Tipo_Activo' => $this->tipo, 'EOP_Estado_Operativo' => I::estado('En Bodega'),
            'SED_Sede' => $this->sede, 'ARE_Area_Ubicacion' => $oficina]));
        // La bodega de una sede que el usuario no ve no se distingue de un área que no existe.
        $ajena = I::area(D::crearSede('Otra '.D::sufijo()));
        $this->hacerBodega($ajena);
        self::assertSame([404, 'AREA_NOT_FOUND'], $this->detalle('POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'BO-'.D::sufijo(),
            'ACT_Fecha_Compra' => '2026-01-01', 'MOD_Modelo' => $this->modelo, 'TAC_Tipo_Activo' => $this->tipo, 'EOP_Estado_Operativo' => I::estado('En Bodega'),
            'SED_Sede' => $this->sede, 'ARE_Area_Ubicacion' => $ajena]));
    }

    public function testLoQueVuelveVaALaBodegaYElDeUsoGeneralTieneResponsable(): void
    {
        $oficina = I::area($this->sede);
        $equipo = $this->alta();
        $bodega = $this->bodegaDeSede();
        $tipoMov = (int) D::conexion()->fetchOne('SELECT MIN("TMO_Tipo_Movimiento") FROM "INV_TIPO_MOVIMIENTO" WHERE "TMO_Nombre" = :n', ['n' => 'Asignación']);
        $persona = strtolower(implode('-', [substr($this->persona, 0, 8), substr($this->persona, 8, 4), substr($this->persona, 12, 4), substr($this->persona, 16, 4), substr($this->persona, 20)]));
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', ['ACT_Activo' => $equipo, 'PER_Persona' => $persona, 'ARE_Area' => $oficina,
            'TMO_Tipo_Movimiento' => $tipoMov, 'MOV_Motivo' => 'Nuevo ingreso']);
        self::assertSame($oficina, $this->area($equipo), 'Entregado: está donde trabaja la persona.');

        // Devuelto sin elegir destino: a la bodega, nunca sin área. A un área común, no.
        self::assertSame([400, 'AREA_IS_NOT_A_WAREHOUSE'], $this->detalle('POST', '/api/v1/trazabilidad/devolucion', ['ACT_Activo' => $equipo,
            'MOV_Motivo' => 'Renuncia', 'ARE_Area_Destino' => $oficina]));
        $this->ok(200, 'POST', '/api/v1/trazabilidad/devolucion', ['ACT_Activo' => $equipo, 'MOV_Motivo' => 'Renuncia']);
        self::assertSame($bodega, $this->area($equipo));
        self::assertSame($bodega, (int) D::conexion()->fetchOne("SELECT \"KDX_Destino_Area\" FROM \"INV_KARDEX\" WHERE \"KDX_Tipo\" = 'DEVOLUCION' AND \"ACT_Activo\" = :a",
            ['a' => Ident::aHex($equipo)]));

        // Uso general: sin responsable no se instala; al retirarlo vuelve a la bodega.
        $tipoImpresora = I::tipo('IMPRESION');
        $impresora = $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'IM-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01',
            'MOD_Modelo' => I::modelo($tipoImpresora), 'TAC_Tipo_Activo' => $tipoImpresora, 'EOP_Estado_Operativo' => I::estado('En Bodega'),
            'SED_Sede' => $this->sede])['ACT_Activo'];
        self::assertSame([400, 'AREA_INSTALLATION_NEEDS_RESPONSIBLE'], $this->detalle('POST', '/api/v1/trazabilidad/instalar-area', ['ACT_Activo' => $impresora,
            'ARE_Area' => $oficina, 'MOV_Motivo' => 'Sala de reuniones']));
        $this->ok(200, 'POST', '/api/v1/trazabilidad/instalar-area', ['ACT_Activo' => $impresora, 'ARE_Area' => $oficina, 'PER_Responsable' => $persona,
            'MOV_Motivo' => 'Sala de reuniones']);
        self::assertSame($oficina, $this->area($impresora));
        $this->ok(200, 'POST', '/api/v1/trazabilidad/retirar-area', ['ACT_Activo' => $impresora, 'MOV_Motivo' => 'A bodega']);
        self::assertSame($bodega, $this->area($impresora));
    }

    public function testLaMigracionUbicaEnLaBodegaLoQueQuedoSinAreaYLoDejaEnElKardex(): void
    {
        $equipo = $this->alta();
        $bodega = $this->bodegaDeSede();
        // Una sede con equipos sin área y sin bodega, como las que quedaron antes de la regla.
        $vieja = D::crearSede('Vieja '.D::sufijo());
        $huerfano = Ident::nuevo();
        D::conexion()->executeStatement('INSERT INTO "INV_ACTIVO" ("ACT_Activo", "ACT_Codigo_Interno", "ACT_Serie_Fabricante", "ACT_Fecha_Compra", "MOD_Modelo", '
            .'"TAC_Tipo_Activo", "EOP_Estado_Operativo", "SED_Sede", "ACT_Instalado") VALUES (:id, :c, :s, DATE \'2026-01-01\', :m, :t, :e, :sede, 0)',
            ['id' => $huerfano, 'c' => 'HU-'.D::sufijo(), 's' => 'HU-'.D::sufijo(), 'm' => $this->modelo, 't' => $this->tipo, 'e' => I::estado('En Bodega'), 'sede' => $vieja]);
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ARE_Area_Ubicacion" = NULL WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($equipo)]);

        $migracion = new Version20261221000000(D::conexion(), new NullLogger());
        $migracion->up(new Schema());
        foreach ($migracion->getSql() as $q) {
            D::conexion()->executeStatement($q->getStatement());
        }

        self::assertSame($bodega, $this->area($equipo), 'Con bodega en su sede: a esa.');
        $nueva = (int) D::conexion()->fetchOne('SELECT "ARE_Area_Ubicacion" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => $huerfano]);
        self::assertSame(['Bodega de TI', 'BODEGA', (string) $vieja], (D::conexion()->fetchNumeric('SELECT a."ARE_Nombre", t."TAR_Codigo", e."SED_Sede" FROM "INV_AREA" a '
            .'JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" '
            .'JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" WHERE a."ARE_Area" = :a', ['a' => $nueva]) ?: []));
        self::assertSame(1, D::contar("SELECT COUNT(*) FROM \"INV_KARDEX\" WHERE \"ACT_Activo\" = :a AND \"KDX_Tipo\" = 'CAMBIO_DATOS' AND \"KDX_Destino_Area\" = :b",
            ['a' => $huerfano, 'b' => $nueva]), 'Una línea de kardex por equipo ubicado.');
        self::assertTrue(I::cadenaKardexIntegra(), 'La cadena del kardex sigue íntegra.');

        // Repetirla no hace nada: ya no queda nadie sin área.
        $antes = D::contar('SELECT COUNT(*) FROM "INV_KARDEX"');
        foreach ($migracion->getSql() as $q) {
            D::conexion()->executeStatement($q->getStatement());
        }
        self::assertSame($antes, D::contar('SELECT COUNT(*) FROM "INV_KARDEX"'));
    }

    private function personaUuid(string $hex): string
    {
        return strtolower(implode('-', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20)]));
    }

    private function asignar(string $equipo, int $area): void
    {
        $tipoMov = (int) D::conexion()->fetchOne('SELECT MIN("TMO_Tipo_Movimiento") FROM "INV_TIPO_MOVIMIENTO" WHERE "TMO_Nombre" = :n', ['n' => 'Asignación']);
        $this->ok(201, 'POST', '/api/v1/trazabilidad/movimientos', ['ACT_Activo' => $equipo, 'PER_Persona' => $this->personaUuid($this->persona), 'ARE_Area' => $area,
            'TMO_Tipo_Movimiento' => $tipoMov, 'MOV_Motivo' => 'Nuevo ingreso']);
    }

    public function testCambiarDeSedeLlevaALaBodegaNuevaYElComponenteSigueASuEquipo(): void
    {
        $otra = D::crearSede('Destino '.D::sufijo());
        $this->token = $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'sedes' => [$this->sede, $otra]]));
        $equipo = $this->alta();
        $componente = $this->alta();
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Activo_Padre" = :p WHERE "ACT_Activo" = :c', ['p' => Ident::aHex($equipo), 'c' => Ident::aHex($componente)]);

        // El componente no se muda solo: va con su equipo.
        self::assertSame([400, 'COMPONENT_FOLLOWS_ITS_ASSET'], $this->detalle('PATCH', "/api/v1/core/activos/{$componente}", ['SED_Sede' => $otra]));
        $this->ok(200, 'PATCH', "/api/v1/core/activos/{$equipo}", ['SED_Sede' => $otra]);
        $bodegaNueva = (int) D::conexion()->fetchOne('SELECT MIN(a."ARE_Area") FROM "INV_AREA" a JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" '
            .'JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" '
            ."WHERE t.\"TAR_Codigo\" = 'BODEGA' AND e.\"SED_Sede\" = :s", ['s' => $otra]);
        self::assertGreaterThan(0, $bodegaNueva);
        self::assertSame($bodegaNueva, $this->area($equipo), 'Queda en la bodega de la sede nueva, no en la de la anterior.');
        $fila = D::conexion()->fetchNumeric('SELECT "ARE_Area_Ubicacion", "SED_Sede" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :c', ['c' => Ident::aHex($componente)]) ?: [];
        self::assertSame([$bodegaNueva, $otra], array_map('intval', $fila), 'El componente va dentro de su equipo.');

        // Ni el lote ni nadie deja un equipo sin dónde está.
        [$estado, $detalle] = $this->detalle('PATCH', '/api/v1/core/activos/lote', ['activos' => [$equipo], 'cambios' => ['ARE_Area_Ubicacion' => null]]);
        self::assertSame(400, $estado);
        self::assertStringContainsString('ASSET_LOCATION_REQUIRED', (string) $detalle);
        self::assertSame($bodegaNueva, $this->area($equipo));
    }

    public function testLaTomaSoloReubicaLoQueEstaEnBodegaYSoloEnAreasDeSuSede(): void
    {
        $libre = $this->alta();
        $entregado = $this->alta();
        $oficina = I::area($this->sede);
        $this->asignar($entregado, $oficina);
        $segunda = I::area($this->sede);
        $this->hacerBodega($segunda);
        $ajena = I::area(D::crearSede('Ajena '.D::sufijo()));
        $codigo = static fn (string $a): string => (string) D::conexion()->fetchOne('SELECT "ACT_Codigo_Interno" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($a)]);

        $toma = $this->ok(201, 'POST', '/api/v1/inventario/tomas', ['SED_Sede' => $this->sede])['TOM_Toma'];
        self::assertSame([400, 'AREA_NOT_IN_SEDE'], $this->detalle('POST', "/api/v1/inventario/tomas/{$toma}/lecturas", ['codigo' => $codigo($libre), 'ARE_Area' => $ajena]));
        $this->ok(201, 'POST', "/api/v1/inventario/tomas/{$toma}/lecturas", ['codigo' => $codigo($libre), 'ARE_Area' => $segunda]);
        $this->ok(201, 'POST', "/api/v1/inventario/tomas/{$toma}/lecturas", ['codigo' => $codigo($entregado), 'ARE_Area' => $segunda]);
        $cierre = $this->ok(200, 'POST', "/api/v1/inventario/tomas/{$toma}/cerrar?actualizar_ubicacion=true");
        self::assertSame([$codigo($entregado)], $cierre['resumen']['no_reubicados'] ?? null, 'El cierre dice qué no movió.');

        self::assertSame($segunda, $this->area($libre), 'En bodega y hallado en otra bodega de la sede: se corrige.');
        self::assertSame($oficina, $this->area($entregado), 'Entregado a una persona: sigue donde dice su custodia.');
        self::assertSame(1, D::contar("SELECT COUNT(*) FROM \"INV_KARDEX\" WHERE \"KDX_Tipo\" = 'INVENTARIO_FISICO' AND \"ACT_Activo\" = :a AND \"KDX_Origen_Area\" = :o",
            ['a' => Ident::aHex($libre), 'o' => $this->bodegaDeSede()]), 'El kardex dice de dónde venía.');
    }

    public function testQuienEsResponsableDeEquiposDeUsoGeneralNoSaleSinTraspasarlos(): void
    {
        $oficina = I::area($this->sede);
        $tipoImpresora = I::tipo('IMPRESION');
        $impresora = $this->ok(201, 'POST', '/api/v1/core/activos', ['ACT_Serie_Fabricante' => 'IM-'.D::sufijo(), 'ACT_Fecha_Compra' => '2026-01-01',
            'MOD_Modelo' => I::modelo($tipoImpresora), 'TAC_Tipo_Activo' => $tipoImpresora, 'EOP_Estado_Operativo' => I::estado('En Bodega'),
            'SED_Sede' => $this->sede])['ACT_Activo'];
        $this->ok(200, 'POST', '/api/v1/trazabilidad/instalar-area', ['ACT_Activo' => $impresora, 'ARE_Area' => $oficina,
            'PER_Responsable' => $this->personaUuid($this->persona), 'MOV_Motivo' => 'Recepción']);

        [$estado, $detalle] = $this->detalle('POST', '/api/v1/trazabilidad/persona/'.$this->personaUuid($this->persona).'/offboarding?desactivar_usuario=false');
        self::assertSame(409, $estado);
        self::assertStringStartsWith('PERSON_IS_RESPONSIBLE_FOR_SHARED_ASSETS:', (string) $detalle);
        self::assertSame(1, D::contar('SELECT "PER_Estado" FROM "INV_PERSONA" WHERE "PER_Persona" = :p', ['p' => $this->persona]), 'Sigue activa: no se hizo nada a medias.');

        $this->ok(200, 'POST', '/api/v1/trazabilidad/retirar-area', ['ACT_Activo' => $impresora, 'MOV_Motivo' => 'A bodega']);
        $this->ok(200, 'POST', '/api/v1/trazabilidad/persona/'.$this->personaUuid($this->persona).'/offboarding?desactivar_usuario=false');
    }

    public function testLaMigracionUbicaLoEntregadoDondeEstaSuCustodia(): void
    {
        $oficina = I::area($this->sede);
        $entregado = $this->alta();
        $this->asignar($entregado, $oficina);
        D::conexion()->executeStatement('UPDATE "INV_ACTIVO" SET "ARE_Area_Ubicacion" = NULL WHERE "ACT_Activo" = :a', ['a' => Ident::aHex($entregado)]);
        $migracion = new Version20261221000000(D::conexion(), new NullLogger());
        $migracion->up(new Schema());
        foreach ($migracion->getSql() as $q) {
            D::conexion()->executeStatement($q->getStatement());
        }
        self::assertSame($oficina, $this->area($entregado), 'No va a la bodega: está con la persona.');
        self::assertTrue(I::cadenaKardexIntegra());
    }
}

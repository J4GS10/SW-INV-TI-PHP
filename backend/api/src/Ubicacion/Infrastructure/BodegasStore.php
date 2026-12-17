<?php

declare(strict_types=1);

namespace App\Ubicacion\Infrastructure;

use App\Db\InsercionOracle;
use Doctrine\DBAL\Connection;

/** Where the IT storerooms of each site are: areas whose type is the system code BODEGA. */
final readonly class BodegasStore
{
    public const string TIPO = 'BODEGA';

    public function __construct(private Connection $conexion)
    {
    }

    /** The oldest storeroom of the site, or null when it has none. */
    public function primeraDeSede(int $sede): ?int
    {
        $area = $this->conexion->fetchOne('SELECT a."ARE_Area" FROM "INV_AREA" a JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" '
            .'JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" '
            .'WHERE t."TAR_Codigo" = :tipo AND e."SED_Sede" = :s ORDER BY a."ARE_Area" FETCH FIRST 1 ROWS ONLY', ['tipo' => self::TIPO, 's' => $sede]);

        return false === $area ? null : (int) $area;
    }

    /** @return array{sede: int, bodega: bool}|null the site of the area and whether it is a storeroom */
    public function area(int $area): ?array
    {
        $f = $this->conexion->fetchAssociative('SELECT e."SED_Sede", t."TAR_Codigo" FROM "INV_AREA" a JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" '
            .'JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" LEFT JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" '
            .'WHERE a."ARE_Area" = :a', ['a' => $area]);

        return false === $f ? null : ['sede' => (int) $f['SED_Sede'], 'bodega' => self::TIPO === $f['TAR_Codigo']];
    }

    public function tieneEquipos(int $area): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_ACTIVO" WHERE "ARE_Area_Ubicacion" = :a AND "ACT_Baja_Fecha" IS NULL FETCH FIRST 1 ROWS ONLY', ['a' => $area]);
    }

    /** Bloquea la fila de la sede hasta el fin de la transacción: serializa la creación de su bodega. */
    public function bloquearSede(int $sede): void
    {
        $this->conexion->fetchOne('SELECT "SED_Sede" FROM "INV_SEDE" WHERE "SED_Sede" = :s FOR UPDATE', ['s' => $sede]);
    }

    public function tipoBodega(): ?int
    {
        $id = $this->conexion->fetchOne('SELECT "TAR_Tipo_Area" FROM "INV_TIPO_AREA" WHERE "TAR_Codigo" = :c', ['c' => self::TIPO]);

        return false === $id ? null : (int) $id;
    }

    public function primerEdificio(int $sede): ?int
    {
        $id = $this->conexion->fetchOne('SELECT "EDI_Edificio" FROM "INV_EDIFICIO" WHERE "SED_Sede" = :s ORDER BY "EDI_Edificio" FETCH FIRST 1 ROWS ONLY', ['s' => $sede]);

        return false === $id ? null : (int) $id;
    }

    public function primerNivel(int $edificio): ?int
    {
        $id = $this->conexion->fetchOne('SELECT "NIV_Nivel" FROM "INV_NIVEL" WHERE "EDI_Edificio" = :e ORDER BY "NIV_Nivel" FETCH FIRST 1 ROWS ONLY', ['e' => $edificio]);

        return false === $id ? null : (int) $id;
    }

    public function crearEdificio(int $sede, string $nombre): int
    {
        return (int) InsercionOracle::insertar($this->conexion, 'INV_EDIFICIO', ['EDI_Nombre' => $nombre, 'SED_Sede' => $sede], 'EDI_Edificio');
    }

    public function crearNivel(int $edificio, string $piso): int
    {
        return (int) InsercionOracle::insertar($this->conexion, 'INV_NIVEL', ['NIV_Numero_Piso' => $piso, 'EDI_Edificio' => $edificio], 'NIV_Nivel');
    }

    public function crearArea(int $nivel, int $tipo, string $nombre): int
    {
        return (int) InsercionOracle::insertar($this->conexion, 'INV_AREA', ['ARE_Nombre' => $nombre, 'ARE_Tipo_Acceso' => 'Restringido',
            'TAR_Tipo_Area' => $tipo, 'ARE_Descripcion' => null, 'NIV_Nivel' => $nivel], 'ARE_Area');
    }
}

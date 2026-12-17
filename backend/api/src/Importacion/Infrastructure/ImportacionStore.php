<?php

declare(strict_types=1);

namespace App\Importacion\Infrastructure;

use App\Db\InsercionOracle;
use App\Importacion\Texto;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** What the asset import reads from the catalogs and writes besides the assets themselves: all that SQL lives here. */
final readonly class ImportacionStore
{
    public function __construct(private Connection $conexion)
    {
    }

    /** Whether any site has closed a month (run it elevated: it must see every site). */
    public function hayCierreMensual(): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM TRC_MONTH_END_CLOSE WHERE MEC_REOPENED_AT IS NULL FETCH FIRST 1 ROWS ONLY');
    }

    public function idEstadoOperativo(string $nombre): ?int
    {
        $id = $this->conexion->fetchOne('SELECT "EOP_Estado_Operativo" FROM "INV_ESTADO_OPERATIVO" WHERE "EOP_Nombre" = :n', ['n' => $nombre]);

        return false === $id || null === $id ? null : (int) $id;
    }

    public function crearMarca(string $nombre): int
    {
        return (int) InsercionOracle::insertar($this->conexion, 'INV_MARCA', ['MAR_Nombre' => $nombre], 'MAR_Marca');
    }

    public function crearModelo(string $nombre, int $marca, int $tipo): int
    {
        return (int) InsercionOracle::insertar($this->conexion, 'INV_MODELO', ['MOD_Nombre' => $nombre, 'MAR_Marca' => $marca, 'TAC_Tipo_Activo' => $tipo], 'MOD_Modelo');
    }

    /** @return list<mixed> */
    public function nombresDeTipos(): array
    {
        return $this->conexion->fetchFirstColumn('SELECT "TAC_Nombre" FROM "INV_TIPO_ACTIVO" ORDER BY "TAC_Nombre"');
    }

    /** @return list<mixed> */
    public function nombresDeAreas(): array
    {
        // Solo bodegas: lo importado entra en bodega.
        $bodegas = array_filter($this->areas(), static fn (array $a): bool => 1 === (int) $a[2]);
        $veces = array_count_values(array_map(static fn (array $a): string => Texto::normalizar($a[1]), $bodegas));
        // La que se llama igual en dos sedes se escribe con su sede: «Bodega de TI (Norte)».
        $nombres = array_map(static fn (array $a): string => $veces[Texto::normalizar($a[1])] > 1 ? self::conSede((string) $a[1], (string) $a[3]) : (string) $a[1], $bodegas);
        sort($nombres, \SORT_NATURAL | \SORT_FLAG_CASE);

        return $nombres;
    }

    public static function conSede(string $area, string $sede): string
    {
        return "{$area} ({$sede})";
    }

    /** @return list<mixed> */
    public function nombresDeMarcas(): array
    {
        return $this->conexion->fetchFirstColumn('SELECT "MAR_Nombre" FROM "INV_MARCA" ORDER BY "MAR_Nombre"');
    }

    /** @return list<string> every internal code visible to the current scope (run it elevated for the whole company) */
    public function codigosInternos(): array
    {
        return array_map('strval', $this->conexion->fetchFirstColumn('SELECT "ACT_Codigo_Interno" FROM "INV_ACTIVO"'));
    }

    /** @return list<array<string, mixed>> TAC_Tipo_Activo, TAC_Nombre, TAC_Prefijo, by id */
    public function tipos(): array
    {
        return $this->conexion->fetchAllAssociative('SELECT "TAC_Tipo_Activo", "TAC_Nombre", "TAC_Prefijo" FROM "INV_TIPO_ACTIVO" ORDER BY "TAC_Tipo_Activo"');
    }

    /** @return list<list<mixed>> [id, name], by id */
    public function marcas(): array
    {
        return $this->conexion->fetchAllNumeric('SELECT "MAR_Marca", "MAR_Nombre" FROM "INV_MARCA" ORDER BY "MAR_Marca"');
    }

    /** @return list<list<mixed>> [id, brand, name], by id */
    public function modelos(): array
    {
        return $this->conexion->fetchAllNumeric('SELECT "MOD_Modelo", "MAR_Marca", "MOD_Nombre" FROM "INV_MODELO" ORDER BY "MOD_Modelo"');
    }

    /** @return list<list<mixed>> [id, name], by id */
    public function areas(): array
    {
        return $this->conexion->fetchAllNumeric('SELECT a."ARE_Area", a."ARE_Nombre", CASE WHEN t."TAR_Codigo" = \'BODEGA\' THEN 1 ELSE 0 END, s."SED_Nombre" '
            .'FROM "INV_AREA" a LEFT JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" '
            .'JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" JOIN "INV_SEDE" s ON s."SED_Sede" = e."SED_Sede" ORDER BY a."ARE_Area"');
    }

    /**
     * @param list<string> $series lowercase, at most 1000
     *
     * @return list<string> those already used by an asset, as «brand id|lowercase serial»
     */
    public function seriesExistentes(array $series): array
    {
        if ([] === $series) {
            return [];
        }

        return array_map('strval', $this->conexion->fetchFirstColumn('SELECT "ACT_MAR_Brand" || \'|\' || LOWER("ACT_Serie_Fabricante") FROM "INV_ACTIVO" WHERE LOWER("ACT_Serie_Fabricante") IN (:s)',
            ['s' => $series], ['s' => ArrayParameterType::STRING]));
    }

    /** The oldest specification type with that name, whatever its case. */
    public function idTipoEspecificacion(string $nombre): ?int
    {
        $id = $this->conexion->fetchOne('SELECT "TES_Tipo_Especificacion" FROM "INV_TIPO_ESPECIFICACION" WHERE LOWER("TES_Nombre") = :n '
            .'ORDER BY "TES_Tipo_Especificacion" FETCH FIRST 1 ROWS ONLY', ['n' => mb_strtolower($nombre)]);

        return false === $id ? null : (int) $id;
    }

    public function crearTipoEspecificacion(string $nombre): int
    {
        return (int) InsercionOracle::insertar($this->conexion, 'INV_TIPO_ESPECIFICACION', ['TES_Nombre' => $nombre], 'TES_Tipo_Especificacion');
    }

    /** Site of an area (area, level, building, site). */
    public function sedeDeArea(int $area): ?int
    {
        $sede = $this->conexion->fetchOne('SELECT e."SED_Sede" FROM "INV_AREA" a JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" '
            .'JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" WHERE a."ARE_Area" = :a', ['a' => $area]);

        return false === $sede || null === $sede ? null : (int) $sede;
    }

    /** @return list<string> */
    public function prefijosDeTipos(): array
    {
        return array_map('strval', $this->conexion->fetchFirstColumn('SELECT "TAC_Prefijo" FROM "INV_TIPO_ACTIVO" WHERE "TAC_Prefijo" IS NOT NULL'));
    }

    /** @return list<mixed> the internal codes that start with that prefix, whatever their case */
    public function codigosConPrefijo(string $prefijo): array
    {
        return $this->conexion->fetchFirstColumn("SELECT \"ACT_Codigo_Interno\" FROM \"INV_ACTIVO\" WHERE UPPER(\"ACT_Codigo_Interno\") LIKE :p ESCAPE '\\'",
            ['p' => mb_strtoupper(addcslashes($prefijo, '%_\\')).'%']);
    }
}

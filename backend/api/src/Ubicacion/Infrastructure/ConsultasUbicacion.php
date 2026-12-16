<?php

declare(strict_types=1);

namespace App\Ubicacion\Infrastructure;

use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;

/** Read-side queries about places, within the sites the current user may see. */
final readonly class ConsultasUbicacion
{
    public function __construct(private Connection $conexion, private Alcance $alcance)
    {
    }

    /**
     * Every visible area with what is needed to show where it is (site, building, floor), ordered by name.
     *
     * @return list<array<string, mixed>> ARE_Area, ARE_Nombre, ARE_Tipo_Acceso, TAR_Tipo_Area, TAR_Codigo, NIV_Nivel, SED_Sede, SED_Nombre, EDI_Nombre, NIV_Numero_Piso
     */
    public function areasConSuRuta(): array
    {
        [$filtro, $parametros] = $this->alcance->filtroSede('e."SED_Sede"');

        return $this->conexion->fetchAllAssociative(
            'SELECT a."ARE_Area", a."ARE_Nombre", a."ARE_Tipo_Acceso", a."TAR_Tipo_Area", ta."TAR_Codigo", a."NIV_Nivel", '
            .'e."SED_Sede", s."SED_Nombre", e."EDI_Nombre", n."NIV_Numero_Piso" '
            .'FROM "INV_AREA" a JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" '
            .'JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" JOIN "INV_SEDE" s ON s."SED_Sede" = e."SED_Sede" '
            .'LEFT JOIN "INV_TIPO_AREA" ta ON ta."TAR_Tipo_Area" = a."TAR_Tipo_Area" '
            .'WHERE '.$filtro.' ORDER BY a."ARE_Nombre", a."ARE_Area"',
            $parametros,
        );
    }

    public function countryId(string $iso): ?int
    {
        return $this->id('SELECT "PAI_Pais" FROM "INV_PAIS" WHERE UPPER(TRIM("PAI_Codigo_ISO")) = UPPER(TRIM(:n))', ['n' => $iso]);
    }

    public function regionId(int $country, string $name): ?int
    {
        return $this->id('SELECT MIN("EST_Estado") FROM "INV_ESTADO" WHERE "PAI_Pais" = :p AND LOWER(TRIM("EST_Nombre")) = LOWER(TRIM(:n))', ['p' => $country, 'n' => $name]);
    }

    public function cityId(int $region, string $name): ?int
    {
        return $this->id('SELECT MIN("MUN_Municipio") FROM "INV_MUNICIPIO" WHERE "EST_Estado" = :p AND LOWER(TRIM("MUN_Nombre")) = LOWER(TRIM(:n))', ['p' => $region, 'n' => $name]);
    }

    /** @return list<array<string, mixed>> every country with its regions and cities, one row each: iso, region and city (null when there is none yet) */
    public function knownPlaces(): array
    {
        return $this->conexion->fetchAllAssociative(
            'SELECT UPPER(p."PAI_Codigo_ISO") "iso", e."EST_Nombre" "region", m."MUN_Nombre" "city" FROM "INV_PAIS" p '
            .'LEFT JOIN "INV_ESTADO" e ON e."PAI_Pais" = p."PAI_Pais" LEFT JOIN "INV_MUNICIPIO" m ON m."EST_Estado" = e."EST_Estado" '
            .'ORDER BY p."PAI_Pais", e."EST_Nombre", m."MUN_Nombre"');
    }

    /** @param array<string, int|string> $parameters */
    private function id(string $sql, array $parameters): ?int
    {
        $id = $this->conexion->fetchOne($sql, $parameters);

        return false === $id || null === $id ? null : (int) $id;
    }
}

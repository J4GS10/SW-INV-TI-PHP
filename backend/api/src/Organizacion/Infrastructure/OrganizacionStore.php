<?php

declare(strict_types=1);

namespace App\Organizacion\Infrastructure;

use App\Crud\Infrastructure\RepositorioEntidad;
use App\Organizacion\Entidades;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;

/**
 * What the organization screens read: sites, departments, their people and what each one holds.
 * Every query is filtered by the scope of the current user. All that SQL lives here.
 */
final readonly class OrganizacionStore
{
    public function __construct(private Connection $conexion, private Alcance $alcance, private RepositorioEntidad $entidades)
    {
    }

    /** @return list<array<string, mixed>> SED_Sede, SED_Nombre, MUN_Nombre, PAI_Nombre, PAI_Codigo_ISO and PAI_Moneda of the sites the current user may see, by name */
    public function sedesVisibles(): array
    {
        [$filtro, $parametros] = $this->alcance->filtroSede('s."SED_Sede"');

        return $this->conexion->fetchAllAssociative(
            'SELECT s."SED_Sede", s."SED_Nombre", m."MUN_Nombre", pa."PAI_Nombre", pa."PAI_Codigo_ISO", pa."PAI_Moneda" FROM "INV_SEDE" s '
            .'LEFT JOIN "INV_MUNICIPIO" m ON m."MUN_Municipio" = s."MUN_Municipio" LEFT JOIN "INV_ESTADO" e ON e."EST_Estado" = m."EST_Estado" '
            .'LEFT JOIN "INV_PAIS" pa ON pa."PAI_Pais" = e."PAI_Pais" WHERE '.$filtro.' ORDER BY s."SED_Nombre"', $parametros);
    }

    /** @return list<array<string, mixed>> every department, by name */
    public function departamentos(): array
    {
        return $this->conexion->fetchAllAssociative('SELECT * FROM "INV_DEPARTAMENTO" ORDER BY "DEP_Nombre"');
    }

    /** @return array<string, mixed>|false */
    public function departamento(int $id): array|false
    {
        return $this->conexion->fetchAssociative('SELECT * FROM "INV_DEPARTAMENTO" WHERE "DEP_Departamento" = :d', ['d' => $id]);
    }

    public function existeDepartamentoLlamado(mixed $nombre): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_DEPARTAMENTO" WHERE "DEP_Nombre" = :n', ['n' => $nombre]);
    }

    /** The country where a site is; null if the site does not exist or has none. */
    public function countryOfSite(int $site): ?int
    {
        $country = $this->conexion->fetchOne('SELECT e."PAI_Pais" FROM "INV_SEDE" s JOIN "INV_MUNICIPIO" m ON m."MUN_Municipio" = s."MUN_Municipio" '
            .'JOIN "INV_ESTADO" e ON e."EST_Estado" = m."EST_Estado" WHERE s."SED_Sede" = :s', ['s' => $site]);

        return false === $country || null === $country ? null : (int) $country;
    }

    /** Whether a person has that corporate e-mail (run it elevated to check the whole company). */
    public function existeCorreo(mixed $correo): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_PERSONA" WHERE LOWER(TRIM("PER_Email_Corporativo")) = LOWER(TRIM(:c))', ['c' => $correo]);
    }

    /** @return array<mixed, mixed> department => visible active people */
    public function personasActivasPorDepartamento(): array
    {
        [$sedes, $parSedes] = $this->alcance->filtroSede('p."SED_Sede"');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 'p');

        return $this->conexion->fetchAllKeyValue('SELECT p."DEP_Departamento", COUNT(*) FROM "INV_PERSONA" p WHERE p."PER_Estado" = 1 AND '.$sedes.' AND '.$per
            .' GROUP BY p."DEP_Departamento"', [...$parSedes, ...$parPer]);
    }

    /** @return array<mixed, mixed> department => visible assets its people hold now */
    public function activosAsignadosPorDepartamento(): array
    {
        [$mov, $parMov] = $this->alcance->lectura('INV_MOVIMIENTO', 'm');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 'p');

        return $this->conexion->fetchAllKeyValue(
            'SELECT p."DEP_Departamento", COUNT(DISTINCT m."ACT_Activo") FROM "INV_PERSONA" p JOIN "INV_MOVIMIENTO" m ON m."PER_Persona" = p."PER_Persona" '
            .'WHERE m."MOV_Fecha_Devolucion" IS NULL AND '.$mov.' AND '.$per.' GROUP BY p."DEP_Departamento"', [...$parMov, ...$parPer]);
    }

    /** @return list<list<mixed>> [department, asset type name, visible assets its people hold now] */
    public function activosAsignadosPorDepartamentoYTipo(): array
    {
        [$mov, $parMov] = $this->alcance->lectura('INV_MOVIMIENTO', 'm');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 'p');
        [$act, $parAct] = $this->alcance->lectura('INV_ACTIVO', 'a');

        return $this->conexion->fetchAllNumeric(
            'SELECT p."DEP_Departamento", t."TAC_Nombre", COUNT(DISTINCT m."ACT_Activo") FROM "INV_PERSONA" p '
            .'JOIN "INV_MOVIMIENTO" m ON m."PER_Persona" = p."PER_Persona" JOIN "INV_ACTIVO" a ON a."ACT_Activo" = m."ACT_Activo" '
            .'JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = a."TAC_Tipo_Activo" WHERE m."MOV_Fecha_Devolucion" IS NULL AND '.$mov.' AND '.$per.' AND '.$act
            .' GROUP BY p."DEP_Departamento", t."TAC_Nombre"', [...$parMov, ...$parPer, ...$parAct]);
    }

    /** @return list<array<string, mixed>> the visible active people of a department, by surname */
    public function personasActivasDe(int $departamento): array
    {
        [$sedes, $parSedes] = $this->alcance->filtroSede('p."SED_Sede"');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 'p');

        return $this->conexion->fetchAllAssociative(
            'SELECT p.* FROM "INV_PERSONA" p WHERE p."DEP_Departamento" = :d AND p."PER_Estado" = 1 AND '.$sedes.' AND '.$per.' ORDER BY p."PER_Primer_Apellido"',
            ['d' => $departamento, ...$parSedes, ...$parPer]);
    }

    /** @return list<array<string, mixed>> what the visible active people of a department hold now, with asset, type, model, brand and area */
    public function custodiasDe(int $departamento): array
    {
        [$sedes, $parSedes] = $this->alcance->filtroSede('p."SED_Sede"');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 'p');
        [$mov, $parMov] = $this->alcance->lectura('INV_MOVIMIENTO', 'm');

        return $this->conexion->fetchAllAssociative(
            'SELECT m."MOV_Movimiento", m."PER_Persona", m."MOV_Fecha_Asignacion", a."ACT_Activo", a."ACT_Codigo_Interno", a."ACT_Hostname", '
            .'a."ACT_Serie_Fabricante", t."TAC_Nombre", mo."MOD_Nombre", ma."MAR_Nombre", ar."ARE_Nombre" FROM "INV_MOVIMIENTO" m '
            .'LEFT JOIN "INV_ACTIVO" a ON a."ACT_Activo" = m."ACT_Activo" LEFT JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = a."TAC_Tipo_Activo" '
            .'LEFT JOIN "INV_MODELO" mo ON mo."MOD_Modelo" = a."MOD_Modelo" LEFT JOIN "INV_MARCA" ma ON ma."MAR_Marca" = mo."MAR_Marca" '
            .'LEFT JOIN "INV_AREA" ar ON ar."ARE_Area" = m."ARE_Area" WHERE m."MOV_Fecha_Devolucion" IS NULL AND '.$mov
            .' AND m."PER_Persona" IN (SELECT p."PER_Persona" FROM "INV_PERSONA" p WHERE p."DEP_Departamento" = :d AND p."PER_Estado" = 1 AND '.$sedes.' AND '.$per.')',
            ['d' => $departamento, ...$parSedes, ...$parPer, ...$parMov]);
    }

    /**
     * The people of the sites in scope, by surname; with `$sinCuenta`, only those who have no user account.
     *
     * @return list<array<string, mixed>> in the format of the person entity
     */
    public function personasDelAlcance(bool $sinCuenta): array
    {
        [$sedes, $parSedes] = $this->alcance->filtroSede('t."SED_Sede"');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 't');
        $condicion = $sinCuenta ? 'NOT EXISTS (SELECT 1 FROM "INV_USUARIO" u WHERE u."PER_Persona" = t."PER_Persona")' : '1 = 1';

        return $this->entidades->listar(Entidades::persona(), "{$condicion} AND t.\"PER_Merged_Into\" IS NULL AND {$sedes} AND {$per}", [...$parSedes, ...$parPer],
            't."PER_Primer_Apellido", t."PER_Primer_Nombre", t."PER_Persona"');
    }

    /**
     * People of the scope whose name, e-mail or employee code contain every word of the search, ignoring case
     * and accents (José = jose). At most `$limite`, by surname: the screens search here instead of loading the
     * whole register and filtering it in the browser.
     *
     * @param list<string> $palabras already without accents and in capitals (self::normalizarBusqueda)
     *
     * @return list<array<string, mixed>>
     */
    public function buscarPersonas(array $palabras, bool $soloActivas, int $limite): array
    {
        [$sedes, $parSedes] = $this->alcance->filtroSede('t."SED_Sede"');
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 't');
        $texto = self::SIN_ACENTOS_INICIO.'t."PER_Primer_Nombre" || \' \' || t."PER_Segundo_Nombre" || \' \' || t."PER_Primer_Apellido" || \' \' '
            .'|| t."PER_Segundo_Apellido" || \' \' || t."PER_Email_Corporativo" || \' \' || t."PER_Employee_Code"'.self::SIN_ACENTOS_FIN;
        $condiciones = ['t."PER_Merged_Into" IS NULL', $sedes, $per];
        $parametros = [...$parSedes, ...$parPer];
        if ($soloActivas) {
            $condiciones[] = 't."PER_Estado" = 1';
        }
        foreach ($palabras as $i => $palabra) {
            $condiciones[] = "{$texto} LIKE :q{$i} ESCAPE '\\'";
            $parametros["q{$i}"] = '%'.addcslashes($palabra, '\\%_').'%';
        }

        return $this->entidades->listar(Entidades::persona(), implode(' AND ', $condiciones), $parametros,
            't."PER_Primer_Apellido", t."PER_Primer_Nombre", t."PER_Persona"', 0, $limite);
    }

    /** @return list<string> the words of a search, in capitals and without accents, as buscarPersonas compares them */
    public static function normalizarBusqueda(string $q): array
    {
        $q = strtr(mb_strtoupper(trim($q)), self::ACENTOS);

        return array_values(array_filter(preg_split('/\s+/u', $q) ?: [], static fn (string $p): bool => '' !== $p));
    }

    private const array ACENTOS = ['Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A', 'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
        'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I', 'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O', 'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U', 'Ñ' => 'N', 'Ç' => 'C'];
    private const string SIN_ACENTOS_INICIO = 'TRANSLATE(UPPER(';
    private const string SIN_ACENTOS_FIN = "), 'ÁÀÄÂÉÈËÊÍÌÏÎÓÒÖÔÚÙÜÛÑÇ', 'AAAAEEEEIIIIOOOOUUUUNC')";

    /** @return array{country: string, encrypted: string}|null the encrypted identity document of a person */
    public function documento(string $id): ?array
    {
        $fila = $this->conexion->fetchAssociative('SELECT "PER_National_Id_Country", "PER_National_Id_Enc" FROM "INV_PERSONA" WHERE "PER_Persona" = :id', ['id' => \App\Dominio\Ident::aHex($id)]);

        return false === $fila || null === $fila['PER_National_Id_Enc'] ? null
            : ['country' => (string) $fila['PER_National_Id_Country'], 'encrypted' => (string) $fila['PER_National_Id_Enc']];
    }

    /** Whether that identity document belongs to a previous job of somebody else (run it elevated to check the whole company). */
    public function documentoAnteriorDeOtra(string $huella, string $persona): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM ORG_PREVIOUS_EMPLOYMENT WHERE PEM_NATIONAL_ID_HASH = :h AND PEM_PER_PERSON <> :p FETCH FIRST 1 ROWS ONLY',
            ['h' => $huella, 'p' => $persona]);
    }

    /** @param array{country: string, encrypted: string, hash: string, hint: string}|null $documento null to remove it */
    public function guardarDocumento(string $id, ?array $documento): void
    {
        $this->conexion->executeStatement('UPDATE "INV_PERSONA" SET "PER_National_Id_Country" = :c, "PER_National_Id_Enc" = :e, '
            .'"PER_National_Id_Hash" = :h, "PER_National_Id_Hint" = :s WHERE "PER_Persona" = :id',
            ['c' => $documento['country'] ?? null, 'e' => $documento['encrypted'] ?? null, 'h' => $documento['hash'] ?? null, 's' => $documento['hint'] ?? null, 'id' => $id]);
    }

    /** @return array<string, mixed>|null the person in the format of its entity, if the current user may see it (also through the history of an asset) */
    public function personaVisible(string $id): ?array
    {
        [$per, $parPer] = $this->alcance->lectura('INV_PERSONA', 't');

        return $this->entidades->listar(Entidades::persona(), 't."PER_Persona" = :id AND '.$per, ['id' => $id, ...$parPer])[0] ?? null;
    }
}

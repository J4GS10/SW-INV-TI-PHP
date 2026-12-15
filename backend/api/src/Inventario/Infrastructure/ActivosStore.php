<?php

declare(strict_types=1);

namespace App\Inventario\Infrastructure;

use App\Dominio\Reloj;
use App\Network\Domain\MacAddress;
use App\Seguridad\Alcance;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Assets as stored, with what they read about their custody, components and catalogs: all that SQL lives here. */
final readonly class ActivosStore
{
    public const array COLUMNAS = ['ACT_Activo', 'ACT_Codigo_Interno', 'ACT_Serie_Fabricante', 'ACT_Hostname', 'ACT_Fecha_Compra',
        'ACT_Fin_Garantia', 'ACT_Costo', 'ACT_Moneda', 'PRV_Proveedor', 'ACT_Factura', 'MOD_Modelo', 'TAC_Tipo_Activo',
        'EOP_Estado_Operativo', 'ACT_Activo_Padre', 'SED_Sede', 'ARE_Area_Ubicacion', 'ACT_Baja_Motivo', 'ACT_Baja_Destino',
        'ACT_Baja_Fecha', 'ACT_Baja_Documento', 'ACT_Baja_Observacion', 'ACT_Instalado', 'ACT_Responsable', 'ACT_Pending_Completion'];
    /** Columnas por las que se puede ordenar la búsqueda: lista cerrada, nunca texto del cliente en el SQL. */
    private const array ORDEN_BUSQUEDA = ['code' => 'ACT_Codigo_Interno', 'serial' => 'ACT_Serie_Fabricante', 'host' => 'ACT_Hostname'];

    /** Columns written as YYYY-MM-DD dates. */
    private const array FECHAS = ['ACT_Fecha_Compra', 'ACT_Fin_Garantia', 'ACT_Baja_Fecha'];

    public function __construct(private Connection $conexion, private Alcance $alcance)
    {
    }

    /** The asset columns, qualified with the alias, for a SELECT. */
    public static function select(string $alias = 'a'): string
    {
        return implode(', ', array_map(static fn (string $c): string => "{$alias}.\"{$c}\"", [...self::COLUMNAS, \App\Db\RowVersions::COLUMN]));
    }

    /** Sin orden válido, el de siempre: lo más reciente primero. El código desempata para que la paginación sea estable. */
    public static function ordenBusqueda(?string $columna, ?string $direccion): string
    {
        if (null === $columna || !isset(self::ORDEN_BUSQUEDA[$columna])) {
            return 'a."ACT_Fecha_Compra" DESC, a."ACT_Codigo_Interno"';
        }
        $sentido = 'desc' === $direccion ? 'DESC' : 'ASC';

        return 'a."'.self::ORDEN_BUSQUEDA[$columna].'" '.$sentido.' NULLS LAST, a."ACT_Codigo_Interno"';
    }

    // ---- Reading ----

    /** @return array<string, mixed>|false the asset, if the current user may see it */
    public function visible(string $id): array|false
    {
        [$alcance, $p] = $this->alcance->lectura('INV_ACTIVO', 'a');

        return $this->conexion->fetchAssociative('SELECT '.self::select().' FROM "INV_ACTIVO" a WHERE a."ACT_Activo" = :id AND '.$alcance, [...$p, 'id' => $id]);
    }

    /** @return array<string, mixed>|false the asset with that internal code, if the current user may see it */
    public function visiblePorCodigo(string $codigo): array|false
    {
        [$alcance, $p] = $this->alcance->lectura('INV_ACTIVO', 'a');

        return $this->conexion->fetchAssociative('SELECT '.self::select().' FROM "INV_ACTIVO" a WHERE a."ACT_Codigo_Interno" = :c AND '.$alcance, [...$p, 'c' => $codigo]);
    }

    /** @return array<string, mixed>|false the asset, whatever its site */
    public function porId(string $id): array|false
    {
        return $this->conexion->fetchAssociative('SELECT '.self::select().' FROM "INV_ACTIVO" a WHERE a."ACT_Activo" = :id', ['id' => $id]);
    }

    /** Locks the asset row until the transaction ends. */
    public function bloquear(string $id): void
    {
        $this->conexion->fetchOne('SELECT 1 FROM "INV_ACTIVO" WHERE "ACT_Activo" = :id FOR UPDATE', ['id' => $id]);
    }

    /** @return list<array<string, mixed>> a page of the visible assets, by internal code */
    public function pagina(int $saltar, int $limite): array
    {
        [$alcance, $p] = $this->alcance->lectura('INV_ACTIVO', 'a');

        return $this->conexion->fetchAllAssociative('SELECT '.self::select().' FROM "INV_ACTIVO" a WHERE '.$alcance
            .' ORDER BY a."ACT_Codigo_Interno" OFFSET :saltar ROWS FETCH NEXT :limite ROWS ONLY', [...$p, 'saltar' => $saltar, 'limite' => $limite]);
    }

    /**
     * A page of the visible assets that match the filters, and how many match in all.
     *
     * @param array<string, mixed> $f q, modelo_id, tipo_activo_id, estado_operativo_id, sede_id, fecha_compra_start, fecha_compra_end, sort, sort_dir, page, per_page
     *
     * @return array{0: int, 1: list<array<string, mixed>>}
     */
    public function buscar(array $f): array
    {
        [$sql, $p] = $this->alcance->lectura('INV_ACTIVO', 'a');
        if (null !== $f['q'] && '' !== $f['q']) {
            // The wildcards the user types are literal (explicit ESCAPE: Oracle has no default one).
            $p['q'] = '%'.addcslashes(mb_strtolower($f['q']), '\\%_').'%';
            $sql .= " AND (LOWER(a.\"ACT_Codigo_Interno\") LIKE :q ESCAPE '\\' OR LOWER(a.\"ACT_Hostname\") LIKE :q ESCAPE '\\' "
                ."OR LOWER(a.\"ACT_Serie_Fabricante\") LIKE :q ESCAPE '\\' OR EXISTS (SELECT 1 FROM NET_INTERFACE n WHERE n.NIC_ACT_ASSET = a.\"ACT_Activo\" AND (n.NIC_IP LIKE :q ESCAPE '\\' OR n.NIC_MAC LIKE :mac)))";
            $p['mac'] = MacAddress::fragment($f['q']) ?? '?';
            $p['mac'] = "%{$p['mac']}%";
        }
        foreach (['modelo_id' => 'MOD_Modelo', 'tipo_activo_id' => 'TAC_Tipo_Activo', 'estado_operativo_id' => 'EOP_Estado_Operativo',
            'sede_id' => 'SED_Sede'] as $filtro => $columna) {
            if (null !== $f[$filtro] && 0 !== $f[$filtro]) {
                $sql .= " AND a.\"{$columna}\" = :{$filtro}";
                $p[$filtro] = $f[$filtro];
            }
        }
        if (null !== $f['fecha_compra_start']) {
            $sql .= " AND a.\"ACT_Fecha_Compra\" >= TO_DATE(:desde, 'YYYY-MM-DD')";
            $p['desde'] = $f['fecha_compra_start'];
        }
        if (null !== $f['fecha_compra_end']) {
            $sql .= " AND a.\"ACT_Fecha_Compra\" <= TO_DATE(:hasta, 'YYYY-MM-DD')";
            $p['hasta'] = $f['fecha_compra_end'];
        }
        $total = (int) $this->conexion->fetchOne('SELECT COUNT(*) FROM "INV_ACTIVO" a WHERE '.$sql, $p);
        $filas = $this->conexion->fetchAllAssociative('SELECT '.self::select().' FROM "INV_ACTIVO" a WHERE '.$sql
            .' ORDER BY '.self::ordenBusqueda($f['sort'] ?? null, $f['sort_dir'] ?? null).' OFFSET :saltar ROWS FETCH NEXT :limite ROWS ONLY',
            [...$p, 'saltar' => ($f['page'] - 1) * $f['per_page'], 'limite' => $f['per_page']]);

        return [$total, $filas];
    }

    /** @return array<string, mixed>|false names of the model, brand, type and operational state of an asset */
    public function relaciones(string $id): array|false
    {
        return $this->conexion->fetchAssociative(
            'SELECT m."MOD_Nombre", ma."MAR_Marca", ma."MAR_Nombre", t."TAC_Nombre", e."EOP_Nombre" FROM "INV_ACTIVO" a '
            .'LEFT JOIN "INV_MODELO" m ON m."MOD_Modelo" = a."MOD_Modelo" LEFT JOIN "INV_MARCA" ma ON ma."MAR_Marca" = m."MAR_Marca" '
            .'LEFT JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = a."TAC_Tipo_Activo" '
            .'LEFT JOIN "INV_ESTADO_OPERATIVO" e ON e."EOP_Estado_Operativo" = a."EOP_Estado_Operativo" WHERE a."ACT_Activo" = :id', ['id' => $id]);
    }

    /** @return list<array<string, mixed>> the assets installed in that one, by internal code */
    public function componentesDe(string $equipo): array
    {
        return $this->conexion->fetchAllAssociative('SELECT '.self::select().' FROM "INV_ACTIVO" a WHERE a."ACT_Activo_Padre" = :e ORDER BY a."ACT_Codigo_Interno"', ['e' => $equipo]);
    }

    /**
     * Componentes obligatorios del tipo del equipo que aún no tiene instalados (o no en la cantidad pedida).
     *
     * @return list<array{TAC_Tipo_Activo: int, TAC_Nombre: string, requeridos: int, instalados: int}>
     */
    public function componentesPendientes(string $equipo): array
    {
        $filas = $this->conexion->fetchAllAssociative(
            'SELECT c."TAC_Componente", t."TAC_Nombre", c."TCP_Cantidad", '
            .'(SELECT COUNT(*) FROM "INV_ACTIVO" x WHERE x."ACT_Activo_Padre" = a."ACT_Activo" AND x."TAC_Tipo_Activo" = c."TAC_Componente") "INSTALADOS" '
            .'FROM "INV_ACTIVO" a JOIN "INV_TIPO_COMPONENTE" c ON c."TAC_Padre" = a."TAC_Tipo_Activo" AND c."TCP_Obligatorio" = 1 '
            .'JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = c."TAC_Componente" WHERE a."ACT_Activo" = :e ORDER BY t."TAC_Nombre"', ['e' => $equipo]);
        $pendientes = [];
        foreach ($filas as $f) {
            if ((int) $f['INSTALADOS'] < (int) $f['TCP_Cantidad']) {
                $pendientes[] = ['TAC_Tipo_Activo' => (int) $f['TAC_Componente'], 'TAC_Nombre' => (string) $f['TAC_Nombre'],
                    'requeridos' => (int) $f['TCP_Cantidad'], 'instalados' => (int) $f['INSTALADOS']];
            }
        }

        return $pendientes;
    }

    /**
     * Lo que se lee de cada componente instalado sin abrirlo: tipo, marca, modelo y sus especificaciones
     * («RAM: 16 GB · Tipo de RAM: DDR4»).
     *
     * @return list<array<string, mixed>>
     */
    public function resumenComponentes(string $equipo): array
    {
        return $this->conexion->fetchAllAssociative(
            'SELECT a."ACT_Activo", t."TAC_Nombre", ma."MAR_Nombre", m."MOD_Nombre", '
            .'(SELECT LISTAGG(te."TES_Nombre" || \': \' || es."ESP_Valor" || CASE WHEN te."TES_Unidad_Medida" IS NULL THEN NULL ELSE \' \' || te."TES_Unidad_Medida" END, \' · \') '
            .'WITHIN GROUP (ORDER BY te."TES_Nombre") FROM "INV_ESPECIFICACION" es JOIN "INV_TIPO_ESPECIFICACION" te ON te."TES_Tipo_Especificacion" = es."TES_Tipo_Especificacion" '
            .'WHERE es."ACT_Activo" = a."ACT_Activo") AS "ESPECIFICACIONES" FROM "INV_ACTIVO" a '
            .'LEFT JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = a."TAC_Tipo_Activo" LEFT JOIN "INV_MODELO" m ON m."MOD_Modelo" = a."MOD_Modelo" '
            .'LEFT JOIN "INV_MARCA" ma ON ma."MAR_Marca" = m."MAR_Marca" WHERE a."ACT_Activo_Padre" = :e', ['e' => $equipo]);
    }

    /**
     * Valores de fábrica del modelo para las especificaciones que usa el tipo: lo que un alta copia sin que nadie lo escriba.
     *
     * @return list<array<string, mixed>>
     */
    public function valoresDeFabrica(int $modelo, int $tipo): array
    {
        return $this->conexion->fetchAllAssociative(
            'SELECT e."TES_Tipo_Especificacion", m.MSP_DEFAULT_VALUE AS "VALOR" FROM "INV_ESPECIFICACION_TIPO_ACTIVO" e '
            .'JOIN CAT_MODEL_SPECIFICATION m ON m.MSP_TES_SPECIFICATION_TYPE = e."TES_Tipo_Especificacion" AND m.MSP_MOD_MODEL = :m '
            .'WHERE e."TAC_Tipo_Activo" = :t AND m.MSP_DEFAULT_VALUE IS NOT NULL', ['m' => $modelo, 't' => $tipo]);
    }

    /** @return mixed the asset this one is installed in (null if none); false when the asset does not exist */
    public function padreDe(mixed $activo): mixed
    {
        return $this->conexion->fetchOne('SELECT "ACT_Activo_Padre" FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', ['a' => $activo]);
    }

    // ---- Uniqueness and catalogs ----

    /**
     * Whether an asset other than `$excepto` has that internal code (run it elevated to check the whole company).
     */
    public function existeCodigo(string $codigo, ?string $excepto = null): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_ACTIVO" WHERE LOWER(TRIM("ACT_Codigo_Interno")) = LOWER(TRIM(:v))'
            .(null === $excepto ? '' : ' AND "ACT_Activo" <> :e').' FETCH FIRST 1 ROWS ONLY',
            null === $excepto ? ['v' => $codigo] : ['v' => $codigo, 'e' => $excepto]);
    }

    /**
     * Whether an asset other than `$excepto`, of the same brand as that model, has that serial number: two
     * manufacturers may use the same one (run it elevated to check the whole company).
     */
    public function existeSerie(string $serie, int $modelo, ?string $excepto = null): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_ACTIVO" WHERE LOWER(TRIM("ACT_Serie_Fabricante")) = LOWER(TRIM(:v))'
            .' AND "ACT_MAR_Brand" = (SELECT "MAR_Marca" FROM "INV_MODELO" WHERE "MOD_Modelo" = :m)'
            .(null === $excepto ? '' : ' AND "ACT_Activo" <> :e').' FETCH FIRST 1 ROWS ONLY',
            ['v' => $serie, 'm' => $modelo, ...(null === $excepto ? [] : ['e' => $excepto])]);
    }

    /** Whether another asset still in service has that hostname, whatever its case (run it elevated to check the whole company). */
    public function hostnameEnUso(string $hostname, ?string $excepto): bool
    {
        return false !== $this->conexion->fetchOne(
            'SELECT 1 FROM "INV_ACTIVO" WHERE LOWER(TRIM("ACT_Hostname")) = LOWER(TRIM(:h)) AND "ACT_Baja_Fecha" IS NULL'.(null === $excepto ? '' : ' AND "ACT_Activo" <> :a').' FETCH FIRST 1 ROWS ONLY',
            ['h' => $hostname, ...(null === $excepto ? [] : ['a' => $excepto])]);
    }

    /** @return array<string, mixed>|false TAC_Prefijo of the asset type; false when the type does not exist */
    public function tipo(mixed $tipo): array|false
    {
        return $this->conexion->fetchAssociative('SELECT "TAC_Prefijo" FROM "INV_TIPO_ACTIVO" WHERE "TAC_Tipo_Activo" = :t', ['t' => $tipo]);
    }

    public function marcaExiste(int $marca): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_MARCA" WHERE "MAR_Marca" = :m', ['m' => $marca]);
    }

    /** Modelo de esa marca con ese nombre (App\Db\ClaveFlexible). */
    public function modeloPorNombre(int $marca, string $nombre): ?int
    {
        $id = $this->conexion->fetchOne('SELECT "MOD_Modelo" FROM "INV_MODELO" WHERE "MAR_Marca" = :m AND '.\App\Db\ClaveFlexible::igual('"MOD_Nombre"', ':n').' FETCH FIRST 1 ROWS ONLY',
            ['m' => $marca, 'n' => $nombre]);

        return false === $id ? null : (int) $id;
    }

    public function crearModelo(string $nombre, int $marca, int $tipo): int
    {
        return (int) \App\Db\InsercionOracle::insertar($this->conexion, 'INV_MODELO', ['MOD_Nombre' => $nombre, 'MAR_Marca' => $marca, 'TAC_Tipo_Activo' => $tipo], 'MOD_Modelo');
    }

    /** Guarda un valor de fábrica del modelo solo si aún no tiene uno para esa característica. */
    public function agregarValorDeFabrica(int $modelo, int $especificacion, string $valor): bool
    {
        return 1 === $this->conexion->executeStatement(
            'INSERT INTO CAT_MODEL_SPECIFICATION (MSP_MOD_MODEL, MSP_TES_SPECIFICATION_TYPE, MSP_DEFAULT_VALUE) '
            .'SELECT :m, :t, :v FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM CAT_MODEL_SPECIFICATION WHERE MSP_MOD_MODEL = :m AND MSP_TES_SPECIFICATION_TYPE = :t)',
            ['m' => $modelo, 't' => $especificacion, 'v' => $valor]);
    }

    public function existeModelo(mixed $modelo): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_MODELO" WHERE "MOD_Modelo" = :m', ['m' => $modelo]);
    }

    // ---- Writing ----

    /**
     * @param array<string, mixed> $columnas column => value, without the dates
     * @param ?string              $compra   YYYY-MM-DD
     * @param ?string              $garantia YYYY-MM-DD
     */
    public function insertar(array $columnas, ?string $compra, ?string $garantia): void
    {
        $nombres = array_keys($columnas);
        $this->conexion->executeStatement('INSERT INTO "INV_ACTIVO" ("'.implode('", "', $nombres).'", "ACT_Fecha_Compra", "ACT_Fin_Garantia") VALUES (:'
            .implode(', :', $nombres).", TO_DATE(:compra, 'YYYY-MM-DD'), TO_DATE(:garantia, 'YYYY-MM-DD'))",
            [...$columnas, 'compra' => $compra, 'garantia' => $garantia]);
    }

    /** @param array<string, mixed> $cambios column => value; the column names come from the validated form or from the code */
    public function actualizar(string $id, array $cambios): void
    {
        if ([] === $cambios) {
            return;
        }
        $sets = [];
        $p = ['id' => $id];
        foreach ($cambios as $c => $v) {
            $sets[] = \in_array($c, self::FECHAS, true) ? "\"{$c}\" = TO_DATE(:{$c}, 'YYYY-MM-DD')" : "\"{$c}\" = :{$c}";
            $p[$c] = \is_bool($v) ? (int) $v : $v;
        }
        $this->conexion->executeStatement('UPDATE "INV_ACTIVO" SET '.implode(', ', $sets).' WHERE "ACT_Activo" = :id', $p);
        if (\array_key_exists('ARE_Area_Ubicacion', $cambios) || \array_key_exists('SED_Sede', $cambios)) {
            self::componentesSiguenA($this->conexion, $id);
        }
    }

    /**
     * Los componentes instalados en un equipo están donde está él: al cambiar su área o su sede, lo siguen. Va en
     * toda escritura de la ubicación de un equipo (aquí y en los demás repositorios que la cambian). Un equipo sin
     * área (de baja) no arrastra a nadie: la baja retira antes sus componentes a la bodega.
     */
    public static function componentesSiguenA(Connection $conexion, mixed $equipo): void
    {
        $conexion->executeStatement('UPDATE "INV_ACTIVO" c SET ("ARE_Area_Ubicacion", "SED_Sede") = '
            .'(SELECT p."ARE_Area_Ubicacion", p."SED_Sede" FROM "INV_ACTIVO" p WHERE p."ACT_Activo" = c."ACT_Activo_Padre") '
            .'WHERE c."ACT_Activo_Padre" = :id AND EXISTS (SELECT 1 FROM "INV_ACTIVO" p WHERE p."ACT_Activo" = c."ACT_Activo_Padre" '
            .'AND p."ARE_Area_Ubicacion" IS NOT NULL AND (DECODE(p."ARE_Area_Ubicacion", c."ARE_Area_Ubicacion", 0, 1) = 1 OR DECODE(p."SED_Sede", c."SED_Sede", 0, 1) = 1))',
            ['id' => $equipo]);
    }

    /** Writes both hostnames in one statement: the unique index is checked when it ends, not halfway. */
    public function swapHostnames(string $first, string $second, ?string $firstName, ?string $secondName): void
    {
        $this->conexion->executeStatement('UPDATE "INV_ACTIVO" SET "ACT_Hostname" = CASE "ACT_Activo" WHEN :a THEN :na ELSE :nb END WHERE "ACT_Activo" IN (:a2, :b)',
            ['a' => $first, 'na' => $firstName, 'nb' => $secondName, 'a2' => $first, 'b' => $second]);
    }

    // ---- Custody ----

    /** @return array<string, mixed>|false the open movement of an asset: MOV_Movimiento, PER_Persona, ARE_Area, TMO_Tipo_Movimiento */
    public function movimientoVigente(string $activo): array|false
    {
        return $this->conexion->fetchAssociative('SELECT "MOV_Movimiento", "PER_Persona", "ARE_Area", "TMO_Tipo_Movimiento" FROM "INV_MOVIMIENTO" '
            .'WHERE "ACT_Activo" = :a AND "MOV_Fecha_Devolucion" IS NULL ORDER BY "MOV_Fecha_Asignacion" DESC FETCH FIRST 1 ROWS ONLY', ['a' => $activo]);
    }

    /**
     * @param list<string> $activos at most 1000
     *
     * @return list<array<string, mixed>> ACT_Activo, PER_Primer_Nombre and PER_Primer_Apellido of who holds each asset now
     */
    public function custodiosDe(array $activos): array
    {
        return $this->conexion->fetchAllAssociative('SELECT m."ACT_Activo", per."PER_Primer_Nombre", per."PER_Primer_Apellido" FROM "INV_MOVIMIENTO" m '
            .'JOIN "INV_PERSONA" per ON per."PER_Persona" = m."PER_Persona" WHERE m."MOV_Fecha_Devolucion" IS NULL AND m."ACT_Activo" IN (:a)',
            ['a' => $activos], ['a' => ArrayParameterType::STRING]);
    }

    /** @return mixed the person who holds the asset, with the open movement locked; false when nobody does */
    public function custodioBloqueado(string $activo): mixed
    {
        return $this->conexion->fetchOne('SELECT "PER_Persona" FROM "INV_MOVIMIENTO" WHERE "ACT_Activo" = :a AND "MOV_Fecha_Devolucion" IS NULL FOR UPDATE', ['a' => $activo]);
    }

    /** Closes the open custody of an asset without a return (it was lost or stolen). */
    public function cerrarCustodia(string $activo, \DateTimeImmutable $ahora): void
    {
        $this->conexion->executeStatement('UPDATE "INV_MOVIMIENTO" SET "MOV_Fecha_Devolucion" = :f WHERE "ACT_Activo" = :a AND "MOV_Fecha_Devolucion" IS NULL',
            ['f' => Reloj::aBd($ahora), 'a' => $activo]);
    }

    // ---- Specifications ----

    /**
     * @param list<string> $activos at most 1000
     *
     * @return list<array<string, mixed>> ESP_Especificacion, TES_Tipo_Especificacion, ESP_Valor and ACT_Activo, oldest first
     */
    public function especificacionesDe(array $activos): array
    {
        return $this->conexion->fetchAllAssociative('SELECT "ESP_Especificacion", "TES_Tipo_Especificacion", "ESP_Valor", "ACT_Activo" '
            .'FROM "INV_ESPECIFICACION" WHERE "ACT_Activo" IN (:a) ORDER BY "ESP_Especificacion"', ['a' => $activos], ['a' => ArrayParameterType::STRING]);
    }

    /** @return list<array<string, mixed>> the specifications of an asset with the name and unit of their type, by type name */
    public function especificacionesConTipo(string $activo): array
    {
        return $this->conexion->fetchAllAssociative('SELECT e."ESP_Especificacion", e."TES_Tipo_Especificacion", t."TES_Nombre", t."TES_Unidad_Medida", e."ESP_Valor" '
            .'FROM "INV_ESPECIFICACION" e JOIN "INV_TIPO_ESPECIFICACION" t ON t."TES_Tipo_Especificacion" = e."TES_Tipo_Especificacion" '
            .'WHERE e."ACT_Activo" = :a ORDER BY t."TES_Nombre", e."ESP_Especificacion"', ['a' => $activo]);
    }

    /** @return array<string, mixed>|false ESP_Especificacion, ESP_Valor, ACT_Activo and TES_Tipo_Especificacion */
    public function especificacion(int $id): array|false
    {
        return $this->conexion->fetchAssociative('SELECT "ESP_Especificacion", "ESP_Valor", "ACT_Activo", "TES_Tipo_Especificacion" FROM "INV_ESPECIFICACION" '
            .'WHERE "ESP_Especificacion" = :id', ['id' => $id]);
    }
}

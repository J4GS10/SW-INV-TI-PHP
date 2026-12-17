<?php

declare(strict_types=1);

namespace App\Inventario\Infrastructure;

use App\Db\InsercionOracle;
use App\Dominio\Reloj;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Inventory counts and their readings as stored, and what a count reads about the assets: all that SQL lives here. */
final readonly class TomasStore
{
    private const string COLUMNAS = 't."TOM_Toma", t."SED_Sede", t."ARE_Area", t."TOM_Estado", t."TOM_Fecha_Inicio", t."TOM_Fecha_Cierre", t."TOM_Observacion", '
        .'t."USU_Usuario", t."TOM_Resumen"';
    private const string LECTURA = '"TLE_Lectura", "TLE_Codigo_Leido", "ACT_Activo", "TLE_Resultado", "ARE_Area", "TLE_Fecha", "TLE_Observacion"';

    public function __construct(private Connection $conexion, private Alcance $alcance)
    {
    }

    /** @return array<string, mixed>|false a count the current user may see, locked when asked */
    public function porId(int $id, bool $bloquear = false): array|false
    {
        [$alcance, $parametros] = $this->alcance->lectura('INV_TOMA_INVENTARIO', 't');

        return $this->conexion->fetchAssociative('SELECT '.self::COLUMNAS.' FROM "INV_TOMA_INVENTARIO" t WHERE t."TOM_Toma" = :id AND '.$alcance.($bloquear ? ' FOR UPDATE' : ''),
            [...$parametros, 'id' => $id]);
    }

    /** @return list<array<string, mixed>> the last 200 counts the current user may see, newest first */
    public function visibles(): array
    {
        [$alcance, $parametros] = $this->alcance->lectura('INV_TOMA_INVENTARIO', 't');

        return $this->conexion->fetchAllAssociative('SELECT '.self::COLUMNAS.' FROM "INV_TOMA_INVENTARIO" t WHERE '.$alcance
            .' ORDER BY t."TOM_Fecha_Inicio" DESC, t."TOM_Toma" DESC FETCH FIRST 200 ROWS ONLY', $parametros);
    }

    /** @return mixed the open count of that site (and area, or of the whole site when null); false when there is none */
    public function abiertaEn(int $sede, ?int $area): mixed
    {
        return $this->conexion->fetchOne("SELECT \"TOM_Toma\" FROM \"INV_TOMA_INVENTARIO\" WHERE \"SED_Sede\" = :s AND \"TOM_Estado\" = 'ABIERTA' AND "
            .(null === $area ? '"ARE_Area" IS NULL' : '"ARE_Area" = :a').' FETCH FIRST 1 ROWS ONLY', null === $area ? ['s' => $sede] : ['s' => $sede, 'a' => $area]);
    }

    /**
     * @param array<string, mixed> $datos
     *
     * @return mixed the id generated for the new row
     */
    public function insertar(string $tabla, array $datos, string $clave): mixed
    {
        return InsercionOracle::insertar($this->conexion, $tabla, $datos, $clave);
    }

    /**
     * Assets the system places in the site (or the area) of a count, in every site scope: complete ones, not decommissioned.
     * Components installed in an asset are not counted apart: they are inside it and are not scanned on their own.
     *
     * @return list<array<string, mixed>> ACT_Activo, ACT_Codigo_Interno, ARE_Area_Ubicacion
     */
    public function esperados(int $sede, ?int $area, ?int $estadoBaja): array
    {
        $parametros = ['s' => $sede];
        $sql = 'SELECT "ACT_Activo", "ACT_Codigo_Interno", "ARE_Area_Ubicacion" FROM "INV_ACTIVO" WHERE "ACT_Pending_Completion" = 0 AND "ACT_Activo_Padre" IS NULL AND "SED_Sede" = :s';
        if (null !== $estadoBaja) {
            $sql .= ' AND "EOP_Estado_Operativo" <> :b';
            $parametros['b'] = $estadoBaja;
        }
        if (null !== $area) {
            $sql .= ' AND "ARE_Area_Ubicacion" = :a';
            $parametros['a'] = $area;
        }

        return $this->alcance->elevado(fn (): array => $this->conexion->fetchAllAssociative($sql.' ORDER BY "ACT_Codigo_Interno"', $parametros));
    }

    /** Whether the asset was already read in this count (a reading that was not itself a repeat). */
    public function yaLeido(int $toma, string $activo): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM "INV_TOMA_LECTURA" WHERE "TOM_Toma" = :t AND "ACT_Activo" = :a '
            ."AND \"TLE_Resultado\" <> 'REPETIDO' FETCH FIRST 1 ROWS ONLY", ['t' => $toma, 'a' => $activo]);
    }

    /**
     * Progress of a count computed in the database: assets expected at the site (or area) and how many of
     * them have at least one reading.
     *
     * @return array{esperados: int, leidos: int}
     */
    public function avance(int $toma, int $sede, ?int $area, ?int $estadoBaja): array
    {
        $parametros = ['s' => $sede, 't' => $toma];
        $sql = 'SELECT COUNT(*) AS "E", NVL(SUM(CASE WHEN EXISTS (SELECT 1 FROM "INV_TOMA_LECTURA" l WHERE l."TOM_Toma" = :t AND l."ACT_Activo" = a."ACT_Activo") '
            .'THEN 1 ELSE 0 END), 0) AS "L" FROM "INV_ACTIVO" a WHERE a."ACT_Pending_Completion" = 0 AND a."ACT_Activo_Padre" IS NULL AND a."SED_Sede" = :s';
        if (null !== $estadoBaja) {
            $sql .= ' AND a."EOP_Estado_Operativo" <> :b';
            $parametros['b'] = $estadoBaja;
        }
        if (null !== $area) {
            $sql .= ' AND a."ARE_Area_Ubicacion" = :ar';
            $parametros['ar'] = $area;
        }
        $fila = $this->alcance->elevado(fn (): array|false => $this->conexion->fetchAssociative($sql, $parametros)) ?: [];

        return ['esperados' => (int) ($fila['E'] ?? 0), 'leidos' => (int) ($fila['L'] ?? 0)];
    }

    /** @return list<array<string, mixed>> the readings of a count, in the order they were taken */
    public function lecturasDe(int $toma): array
    {
        return $this->conexion->fetchAllAssociative('SELECT '.self::LECTURA.' FROM "INV_TOMA_LECTURA" WHERE "TOM_Toma" = :t ORDER BY "TLE_Lectura"', ['t' => $toma]);
    }

    /** @return array<string, mixed>|false */
    public function lectura(int $lectura): array|false
    {
        return $this->conexion->fetchAssociative('SELECT '.self::LECTURA.' FROM "INV_TOMA_LECTURA" WHERE "TLE_Lectura" = :l', ['l' => $lectura]);
    }

    /**
     * The asset with that internal code or serial, whatever its site (a reading may find one from elsewhere); false
     * when unknown. Two brands may share a serial: the internal code wins, then the asset expected at that site.
     */
    public function activoPorCodigo(string $codigo, int $sede): mixed
    {
        return $this->alcance->elevado(fn (): mixed => $this->conexion->fetchAssociative('SELECT "ACT_Activo", "ACT_Codigo_Interno", "ACT_Hostname", '
            .'"EOP_Estado_Operativo", "SED_Sede", "ARE_Area_Ubicacion", "ACT_Activo_Padre" FROM "INV_ACTIVO" WHERE LOWER("ACT_Codigo_Interno") = :c OR LOWER("ACT_Serie_Fabricante") = :c '
            .'ORDER BY CASE WHEN LOWER("ACT_Codigo_Interno") = :c THEN 0 WHEN "SED_Sede" = :s THEN 1 ELSE 2 END, "ACT_Codigo_Interno" FETCH FIRST 1 ROWS ONLY', ['c' => mb_strtolower($codigo), 's' => $sede]));
    }

    /** @param array<string, mixed> $pendiente what the background closing needs to finish */
    public function marcarCerrando(int $toma, array $pendiente): void
    {
        $this->conexion->executeStatement("UPDATE \"INV_TOMA_INVENTARIO\" SET \"TOM_Estado\" = 'CERRANDO', \"TOM_Resumen\" = :r WHERE \"TOM_Toma\" = :id",
            ['r' => json_encode($pendiente, \JSON_THROW_ON_ERROR), 'id' => $toma], ['r' => ParameterType::LARGE_OBJECT]);
    }

    public function volverAAbierta(int $toma): void
    {
        $this->conexion->executeStatement("UPDATE \"INV_TOMA_INVENTARIO\" SET \"TOM_Estado\" = 'ABIERTA', \"TOM_Resumen\" = NULL WHERE \"TOM_Toma\" = :id", ['id' => $toma]);
    }

    /** @return list<mixed> the counts whose closing started and has not finished, oldest first */
    public function enCierre(): array
    {
        return $this->conexion->fetchFirstColumn("SELECT \"TOM_Toma\" FROM \"INV_TOMA_INVENTARIO\" WHERE \"TOM_Estado\" = 'CERRANDO' ORDER BY \"TOM_Toma\"");
    }

    public function ubicarActivo(string $activo, mixed $area): void
    {
        $this->conexion->executeStatement('UPDATE "INV_ACTIVO" SET "ARE_Area_Ubicacion" = :a WHERE "ACT_Activo" = :id', ['a' => $area, 'id' => $activo]);
        ActivosStore::componentesSiguenA($this->conexion, $activo);
    }

    /** @param array<string, mixed> $resumen */
    public function cerrar(int $toma, array $resumen, \DateTimeImmutable $ahora): void
    {
        $this->conexion->executeStatement("UPDATE \"INV_TOMA_INVENTARIO\" SET \"TOM_Estado\" = 'CERRADA', \"TOM_Fecha_Cierre\" = :f, \"TOM_Resumen\" = :r WHERE \"TOM_Toma\" = :id",
            ['f' => Reloj::aBd($ahora), 'r' => json_encode($resumen, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), 'id' => $toma],
            ['r' => ParameterType::LARGE_OBJECT]);
    }

    public function anular(int $toma, \DateTimeImmutable $ahora): void
    {
        $this->conexion->executeStatement("UPDATE \"INV_TOMA_INVENTARIO\" SET \"TOM_Estado\" = 'ANULADA', \"TOM_Fecha_Cierre\" = :f WHERE \"TOM_Toma\" = :id",
            ['f' => Reloj::aBd($ahora), 'id' => $toma]);
    }
}

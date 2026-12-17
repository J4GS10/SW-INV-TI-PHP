<?php

declare(strict_types=1);

namespace App\Inventario\Infrastructure;

use App\Crud\Esquema;
use App\Dominio\Reloj;
use App\Inventario\Valoracion;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;

/**
 * The month-end snapshot as data: what it reads to compute it (assets, consumables, licences, maintenance,
 * by site and currency, within the sites the current user may see) and where the frozen one is kept.
 * The rules about when a month may be closed are in App\Inventario\CierreMensual.
 */
final readonly class FotoCierreMensual
{
    public function __construct(private Connection $conexion, private Alcance $alcance, private \App\Config\Ajustes $ajustes)
    {
    }

    /**
     * Runs the reading with every query seeing the database at the same instant (a READ ONLY transaction:
     * Oracle consistent read, nobody is blocked). Inside another transaction it just runs.
     *
     * @template T
     *
     * @param \Closure(): T $lectura
     *
     * @return T
     */
    public function enUnInstante(\Closure $lectura): mixed
    {
        if ($this->conexion->isTransactionActive()) {
            return $lectura();
        }
        $this->conexion->beginTransaction();
        try {
            $this->conexion->executeStatement('SET TRANSACTION READ ONLY');

            return $lectura();
        } finally {
            $this->conexion->rollBack();
        }
    }

    /**
     * Freezes the snapshot of a month and site. false when that period was already closed (two closings at once: the unique key lets one through).
     *
     * @param array<string, mixed> $foto
     */
    public function guardar(int $anio, int $mes, ?int $sede, array $foto, string $usuario): bool
    {
        try {
            $this->conexion->executeStatement('INSERT INTO TRC_MONTH_END_CLOSE (MEC_YEAR, MEC_MONTH, MEC_SED_SITE, MEC_SNAPSHOT, MEC_USU_CLOSED_BY) VALUES (:a, :m, :s, :f, :u)',
                ['a' => $anio, 'm' => $mes, 's' => $sede, 'f' => json_encode($foto, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR), 'u' => $usuario], ['f' => ParameterType::LARGE_OBJECT]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * ¿El mes ya tiene un cierre del otro alcance? Con $sede null: algún cierre de una sede; con una sede:
     * el de todas las sedes. Los dos juntos contarían dos veces lo mismo en Contabilidad.
     */
    public function cerradoEnOtroAlcance(int $anio, int $mes, ?int $sede): bool
    {
        $otro = null === $sede ? 'IS NOT NULL' : 'IS NULL';

        // Sin el filtro por sede: quien trabaja en una sola no ve el cierre de todas y cerraría el mes dos veces.
        return $this->alcance->elevado(fn (): int => (int) $this->conexion->fetchOne("SELECT COUNT(*) FROM TRC_MONTH_END_CLOSE WHERE MEC_YEAR = :a AND MEC_MONTH = :m AND MEC_SED_SITE {$otro} AND MEC_REOPENED_AT IS NULL",
            ['a' => $anio, 'm' => $mes])) > 0;
    }

    /**
     * Último mes con un cierre vigente que abarca la sede (el de la sede o el de todas), como «AAAA-MM»; null si no hay.
     * Lo leen todos los roles que registran fechas: se consulta sin el filtro por sede.
     */
    public function ultimoMesCerrado(?int $sede): ?string
    {
        $f = $this->alcance->elevado(fn (): array|false => $this->conexion->fetchAssociative(
            'SELECT MEC_YEAR "A", MEC_MONTH "M" FROM TRC_MONTH_END_CLOSE WHERE MEC_REOPENED_AT IS NULL AND (MEC_SED_SITE IS NULL OR MEC_SED_SITE = :s) '
            .'ORDER BY MEC_YEAR DESC, MEC_MONTH DESC FETCH FIRST 1 ROWS ONLY', ['s' => $sede]));

        return false === $f ? null : \sprintf('%04d-%02d', (int) $f['A'], (int) $f['M']);
    }

    /**
     * Serializa los cierres (son pocos al mes): dos cierres simultáneos de alcances distintos no pasan los dos
     * la comprobación anterior. EXCLUSIVE solo frena a otros escritores de la tabla; las lecturas siguen.
     */
    public function bloquearCierres(): void
    {
        $this->conexion->executeStatement('LOCK TABLE TRC_MONTH_END_CLOSE IN EXCLUSIVE MODE');
    }

    /** Marca como reabierto el cierre vigente del mes y alcance. La foto no se borra. @return bool false si no había cierre vigente */
    public function reabrir(int $anio, int $mes, ?int $sede, string $usuario, string $motivo): bool
    {
        return 1 === $this->conexion->executeStatement(
            'UPDATE TRC_MONTH_END_CLOSE SET MEC_REOPENED_AT = SYSTIMESTAMP, MEC_USU_REOPENED_BY = :u, MEC_REOPEN_REASON = :r '
            .'WHERE MEC_YEAR = :a AND MEC_MONTH = :m AND NVL(MEC_SED_SITE, 0) = :s AND MEC_REOPENED_AT IS NULL',
            ['u' => $usuario, 'r' => $motivo, 'a' => $anio, 'm' => $mes, 's' => $sede ?? 0]);
    }

    /**
     * Cierres anteriores del mes que se reabrieron, del más reciente al más antiguo.
     *
     * @return list<array{closed_at: string, closed_by: ?string, reopened_at: string, reopened_by: ?string, reason: string}>
     */
    public function reaperturas(int $anio, int $mes, ?int $sede): array
    {
        $filas = $this->conexion->fetchAllAssociative(
            'SELECT c.MEC_CLOSED_AT, uc."USU_Username" AS CERRO, c.MEC_REOPENED_AT, ur."USU_Username" AS REABRIO, c.MEC_REOPEN_REASON '
            .'FROM TRC_MONTH_END_CLOSE c LEFT JOIN "INV_USUARIO" uc ON uc."USU_Usuario" = c.MEC_USU_CLOSED_BY '
            .'LEFT JOIN "INV_USUARIO" ur ON ur."USU_Usuario" = c.MEC_USU_REOPENED_BY '
            .'WHERE c.MEC_YEAR = :a AND c.MEC_MONTH = :m AND NVL(c.MEC_SED_SITE, 0) = :s AND c.MEC_REOPENED_AT IS NOT NULL ORDER BY c.MEC_REOPENED_AT DESC',
            ['a' => $anio, 'm' => $mes, 's' => $sede ?? 0]);

        return array_map(static fn (array $f): array => [
            'closed_at' => (string) $f['MEC_CLOSED_AT'], 'closed_by' => null === $f['CERRO'] ? null : (string) $f['CERRO'],
            'reopened_at' => (string) $f['MEC_REOPENED_AT'], 'reopened_by' => null === $f['REABRIO'] ? null : (string) $f['REABRIO'],
            'reason' => (string) $f['MEC_REOPEN_REASON'],
        ], $filas);
    }

    private static function dos(string $v): string
    {
        return Valoracion::redondear('' === $v ? '0' : $v, 2);
    }

    /**
     * Trabajo sin resolver que cambiaría las cifras si se resuelve después del cierre: la pantalla
     * lo avisa antes de congelar el mes. Solo cuenta lo que el usuario puede ver (VPD).
     *
     * @return array{aprobaciones: int, ingresos: int}
     */
    public function pendientes(?int $sede): array
    {
        $ingresos = "SELECT COUNT(*) FROM PUR_GOODS_RECEIPT WHERE GRC_STATUS IN ('REGISTERED', 'PENDING_APPROVAL')";

        return [
            'aprobaciones' => (int) $this->conexion->fetchOne("SELECT COUNT(*) FROM \"INV_APROBACION\" WHERE \"APR_Estado\" = 'PENDIENTE'"),
            'ingresos' => (int) (null === $sede
                ? $this->conexion->fetchOne($ingresos)
                : $this->conexion->fetchOne($ingresos.' AND GRC_SED_SITE = :s', ['s' => $sede])),
        ];
    }

    public function nombreDeSede(int $sede): string
    {
        return (string) $this->conexion->fetchOne('SELECT "SED_Nombre" FROM "INV_SEDE" WHERE "SED_Sede" = :s', ['s' => $sede]);
    }

    /**
     * La foto que vale para la sede: la suya o, si el mes se cerró para todas, la parte de esa foto que le corresponde
     * (y que el usuario puede ver). Así el mes no aparece abierto por sede ni se pierde el enlace con el siguiente.
     *
     * @return array<string, mixed>|null
     */
    public function vigente(int $anio, int $mes, ?int $sede): ?array
    {
        $propia = $this->congelado($anio, $mes, $sede);
        if (null !== $propia) {
            return $propia;
        }
        $todas = $this->alcance->elevado(fn (): ?array => $this->congelado($anio, $mes, null));
        if (null === $todas) {
            return null;
        }
        foreach (['activos', 'altas', 'bajas', 'consumibles', 'manuales', 'mantenimiento'] as $seccion) {
            $todas[$seccion] = array_values(array_filter($todas[$seccion] ?? [], fn (array $f): bool => $this->alcance->permite($f['SED_Sede'])
                && (null === $sede || $f['SED_Sede'] === $sede)));
        }

        return [...$todas, 'SED_Sede' => $sede, 'all_sites_close' => true];
    }

    /** @return array<string, mixed>|null */
    public function congelado(int $anio, int $mes, ?int $sede): ?array
    {
        $fila = $this->conexion->fetchAssociative('SELECT c.MEC_SNAPSHOT, c.MEC_CLOSED_AT, u."USU_Username" AS CLOSED_BY FROM TRC_MONTH_END_CLOSE c LEFT JOIN "INV_USUARIO" u ON u."USU_Usuario" = c.MEC_USU_CLOSED_BY '
            .'WHERE c.MEC_YEAR = :a AND c.MEC_MONTH = :m AND NVL(c.MEC_SED_SITE, 0) = :s AND c.MEC_REOPENED_AT IS NULL', ['a' => $anio, 'm' => $mes, 's' => $sede ?? 0]);
        if (false === $fila) {
            return null;
        }

        return [...json_decode((string) $fila['MEC_SNAPSHOT'], true, 512, \JSON_THROW_ON_ERROR), 'frozen' => true, 'closed_at' => (string) $fila['MEC_CLOSED_AT'], 'closed_by' => $fila['CLOSED_BY']];
    }

    /** @return array<string, mixed> */
    public function calcular(int $anio, int $mes, ?int $sede): array
    {
        $inicio = \sprintf('%04d-%02d-01', $anio, $mes);
        $fin = (new \DateTimeImmutable($inicio))->modify('last day of this month')->format('Y-m-d');
        $anterior = (new \DateTimeImmutable($inicio))->modify('-1 day')->format('Y-m-d');
        // Cortes en días de la organización (ORG_TIMEZONE): un movimiento a las 20:00 del último día del mes,
        // hora local, pertenece a ese mes aunque en UTC ya sea el día siguiente.
        $inicioDt = Reloj::finDiaLocal($anterior, $this->ajustes->zonaHoraria);
        $finDt = Reloj::finDiaLocal($fin, $this->ajustes->zonaHoraria);
        $sedes = [];
        foreach ($this->conexion->fetchAllNumeric('SELECT "SED_Sede", "SED_Nombre" FROM "INV_SEDE"') as [$id, $n]) {
            $sedes[(int) $id] = (string) $n;
        }
        $activos = $this->activos($inicio, $fin, $anterior, $sede);
        $previo = $this->vigente((int) substr($anterior, 0, 4), (int) substr($anterior, 5, 2), $sede);
        if (null !== $previo) {
            $activos['resumen'] = $this->enlazar($activos['resumen'], $previo['activos'] ?? []);
        }
        $datos = ['anio' => $anio, 'mes' => $mes, 'periodo_enlazado' => null === $previo ? null : substr($anterior, 0, 7), 'desde' => $inicio, 'hasta' => $fin, 'SED_Sede' => $sede,
            'activos' => $activos['resumen'], 'altas' => $activos['altas'], 'bajas' => $activos['bajas'],
            'consumibles' => $this->consumibles($inicioDt, $finDt, $sede), 'manuales' => $this->movimientosManuales($inicioDt, $finDt, $sede),
            'licencias' => $this->licencias($fin), 'mantenimiento' => $this->mantenimiento($inicioDt, $finDt, $sede)];
        foreach (['activos', 'altas', 'bajas', 'consumibles', 'manuales', 'mantenimiento'] as $seccion) {
            foreach ($datos[$seccion] as $i => $fila) {
                $datos[$seccion][$i]['sede'] = null === $fila['SED_Sede'] ? null : ($sedes[$fila['SED_Sede']] ?? null);
            }
        }

        return $datos;
    }

    /**
     * El saldo inicial es el final de la foto del mes anterior. Lo que cambió después de congelarla (un ingreso con fecha
     * de ese mes confirmado más tarde, un costo corregido, un traslado entre sedes) va en su propia columna:
     * inicial + ajustes + altas − bajas = final.
     *
     * @param list<array<string, mixed>> $resumen
     * @param list<array<string, mixed>> $previo  los activos de la foto anterior
     *
     * @return list<array<string, mixed>>
     */
    private function enlazar(array $resumen, array $previo): array
    {
        $clave = static fn (array $f): string => ($f['SED_Sede'] ?? '').'|'.($f['moneda'] ?? '');
        $porClave = array_column(array_map(static fn (array $f): array => [$clave($f), $f], $resumen), 1, 0);
        $cerrado = [];
        foreach ($previo as $f) {
            if (null !== $f['SED_Sede'] && !$this->alcance->permite((int) $f['SED_Sede'])) {
                continue;
            }
            $cerrado[$clave($f)] = $f;
            $porClave[$clave($f)] ??= ['SED_Sede' => $f['SED_Sede'], 'moneda' => $f['moneda'],
                ...array_merge(...array_map(static fn (string $c): array => ["{$c}_cantidad" => 0, "{$c}_valor" => '0.00', "{$c}_sin_costo" => 0], ['inicial', 'altas', 'bajas', 'final']))];
        }
        ksort($porClave, \SORT_NATURAL);

        return array_values(array_map(static function (array $f) use ($cerrado, $clave): array {
            $antes = $cerrado[$clave($f)] ?? ['final_cantidad' => 0, 'final_valor' => '0.00', 'final_sin_costo' => 0];

            return [...$f, 'ajuste_cantidad' => (int) $f['inicial_cantidad'] - (int) $antes['final_cantidad'],
                'ajuste_valor' => bcsub(\App\Dominio\Decimal::de($f['inicial_valor']), \App\Dominio\Decimal::de($antes['final_valor']), 2),
                'inicial_cantidad' => (int) $antes['final_cantidad'], 'inicial_valor' => self::dos((string) $antes['final_valor']), 'inicial_sin_costo' => (int) $antes['final_sin_costo']];
        }, $porClave));
    }

    /**
     * Entradas sin documento y salidas sin persona ni equipo: no pasan por una aprobación, así que quien revisa el
     * cierre las ve una por una, con quién las hizo y por qué.
     *
     * @return list<array<string, mixed>>
     */
    private function movimientosManuales(string $inicio, string $fin, ?int $sede): array
    {
        [$alcance, $pa] = $this->alcance->lectura('INV_CONSUMIBLE', 'c');

        return array_map(static fn (array $f): array => ['fecha' => Reloj::iso(Reloj::desdeBd((string) $f['KDX_Fecha'])), 'tipo' => 'CONSUMIBLE_ENTRADA' === $f['KDX_Tipo'] ? 'ENTRADA' : 'SALIDA',
            'nombre' => $f['CON_Nombre'], 'SED_Sede' => null === $f['SED_Sede'] ? null : (int) $f['SED_Sede'], 'cantidad' => abs((int) $f['KDX_Cantidad']),
            'motivo' => $f['KDX_Motivo'], 'usuario' => $f['USU_Username']],
            $this->conexion->fetchAllAssociative('SELECT k."KDX_Fecha", k."KDX_Tipo", c."CON_Nombre", c."SED_Sede", k."KDX_Cantidad", k."KDX_Motivo", u."USU_Username" '
                .'FROM "INV_KARDEX" k JOIN "INV_CONSUMIBLE" c ON c."CON_Consumible" = k."CON_Consumible" LEFT JOIN "INV_USUARIO" u ON u."USU_Usuario" = k."USU_Usuario" '
                ."WHERE k.\"KDX_Fecha\" > :i AND k.\"KDX_Fecha\" <= :f AND ((k.\"KDX_Tipo\" = 'CONSUMIBLE_ENTRADA' AND k.\"KDX_Documento_Tipo\" IS NULL) "
                ."OR (k.\"KDX_Tipo\" = 'CONSUMIBLE_SALIDA' AND k.\"KDX_Destino_Persona\" IS NULL AND k.\"KDX_Destino_Activo\" IS NULL)) AND ".$alcance
                .(null === $sede ? '' : ' AND c."SED_Sede" = :sede').' ORDER BY k."KDX_Fecha", k."KDX_Evento"',
                [...$pa, 'i' => $inicio, 'f' => $fin, ...(null === $sede ? [] : ['sede' => $sede])]));
    }

    /** @return array{resumen: list<array<string, mixed>>, altas: list<array<string, mixed>>, bajas: list<array<string, mixed>>} */
    private function activos(string $inicio, string $fin, string $anterior, ?int $sede): array
    {
        [$alcance, $pa] = $this->alcance->lectura('INV_ACTIVO', 'a');
        $filtro = $alcance.(null === $sede ? '' : ' AND a."SED_Sede" = :sede');
        $base = null === $sede ? $pa : [...$pa, 'sede' => $sede];
        $vigente = static fn (string $p): string => "a.\"ACT_Fecha_Compra\" <= TO_DATE(:{$p}, 'YYYY-MM-DD') AND (a.\"ACT_Baja_Fecha\" IS NULL OR a.\"ACT_Baja_Fecha\" > TO_DATE(:{$p}, 'YYYY-MM-DD'))";
        $entre = static fn (string $col): string => "a.\"{$col}\" BETWEEN TO_DATE(:ini, 'YYYY-MM-DD') AND TO_DATE(:fin, 'YYYY-MM-DD')";
        $grupos = [];
        $sumar = function (string $clave, string $cond, array $p) use (&$grupos, $filtro, $base): void {
            foreach ($this->conexion->fetchAllNumeric('SELECT a."SED_Sede", a."ACT_Moneda", COUNT(*), NVL(SUM(a."ACT_Costo"), 0), COUNT(a."ACT_Costo") FROM "INV_ACTIVO" a WHERE '
                .$cond.' AND '.$filtro.' GROUP BY a."SED_Sede", a."ACT_Moneda"', [...$base, ...$p]) as [$s, $moneda, $n, $valor, $conCosto]) {
                $k = ($s ?? '').'|'.$moneda;
                $grupos[$k] ??= ['SED_Sede' => null === $s ? null : (int) $s, 'moneda' => $moneda];
                $grupos[$k]["{$clave}_cantidad"] = ($grupos[$k]["{$clave}_cantidad"] ?? 0) + (int) $n;
                $grupos[$k]["{$clave}_valor"] = bcadd(\App\Dominio\Decimal::de($grupos[$k]["{$clave}_valor"] ?? '0'), \App\Dominio\Decimal::de($valor), 2);
                $grupos[$k]["{$clave}_sin_costo"] = ($grupos[$k]["{$clave}_sin_costo"] ?? 0) + ((int) $n - (int) $conCosto);
            }
        };
        $sumar('inicial', $vigente('dia'), ['dia' => $anterior]);
        $sumar('altas', $entre('ACT_Fecha_Compra'), ['ini' => $inicio, 'fin' => $fin]);
        $sumar('bajas', $entre('ACT_Baja_Fecha')." AND a.\"ACT_Fecha_Compra\" <= TO_DATE(:fin, 'YYYY-MM-DD')", ['ini' => $inicio, 'fin' => $fin]);
        $sumar('final', $vigente('dia'), ['dia' => $fin]);
        $resumen = [];
        foreach ($grupos as $g) {
            $fila = ['SED_Sede' => $g['SED_Sede'], 'moneda' => $g['moneda']];
            foreach (['inicial', 'altas', 'bajas', 'final'] as $c) {
                $fila["{$c}_cantidad"] = $g["{$c}_cantidad"] ?? 0;
                $fila["{$c}_valor"] = self::dos($g["{$c}_valor"] ?? '0');
                $fila["{$c}_sin_costo"] = $g["{$c}_sin_costo"] ?? 0;
            }
            $resumen[] = $fila;
        }
        usort($resumen, static fn (array $a, array $b): int => [$a['SED_Sede'] ?? 0, $a['moneda'] ?? ''] <=> [$b['SED_Sede'] ?? 0, $b['moneda'] ?? '']);
        $detalle = fn (string $cond): array => array_map(static fn (array $f): array => ['codigo' => $f['ACT_Codigo_Interno'], 'serie' => $f['ACT_Serie_Fabricante'],
            'tipo' => $f['TAC_Nombre'], 'modelo' => $f['MOD_Nombre'], 'SED_Sede' => null === $f['SED_Sede'] ? null : (int) $f['SED_Sede'],
            'fecha_compra' => substr((string) $f['ACT_Fecha_Compra'], 0, 10), 'fecha_baja' => null === $f['ACT_Baja_Fecha'] ? null : substr((string) $f['ACT_Baja_Fecha'], 0, 10),
            'motivo_baja' => $f['ACT_Baja_Motivo'], 'costo' => null === $f['ACT_Costo'] ? null : Esquema::decimal((string) $f['ACT_Costo'], 2),
            'moneda' => $f['ACT_Moneda'], 'factura' => $f['ACT_Factura']],
            $this->conexion->fetchAllAssociative('SELECT a."ACT_Codigo_Interno", a."ACT_Serie_Fabricante", t."TAC_Nombre", m."MOD_Nombre", a."SED_Sede", a."ACT_Fecha_Compra", '
                .'a."ACT_Baja_Fecha", a."ACT_Baja_Motivo", a."ACT_Costo", a."ACT_Moneda", a."ACT_Factura" FROM "INV_ACTIVO" a JOIN "INV_TIPO_ACTIVO" t ON t."TAC_Tipo_Activo" = a."TAC_Tipo_Activo" '
                .'JOIN "INV_MODELO" m ON m."MOD_Modelo" = a."MOD_Modelo" WHERE '.$cond.' AND '.$filtro.' ORDER BY a."ACT_Codigo_Interno"', [...$base, 'ini' => $inicio, 'fin' => $fin]));

        return ['resumen' => $resumen, 'altas' => $detalle($entre('ACT_Fecha_Compra')), 'bajas' => $detalle($entre('ACT_Baja_Fecha'))];
    }

    /**
     * Saldo inicial, movimientos y saldo final de cada consumible del alcance. Tres consultas en total, haya los
     * consumibles que haya: el saldo de un momento es el del último evento del kardex hasta ese momento
     * (KEEP DENSE_RANK LAST, el mismo orden fecha y evento de siempre).
     *
     * @return list<array<string, mixed>>
     */
    private function consumibles(string $inicio, string $fin, ?int $sede): array
    {
        [$alcance, $pa] = $this->alcance->lectura('INV_CONSUMIBLE', 'c');
        $filtro = $alcance.(null === $sede ? '' : ' AND c."SED_Sede" = :sede');
        $base = null === $sede ? $pa : [...$pa, 'sede' => $sede];
        $saldos = function (string $momento) use ($filtro, $base): array {
            $porConsumible = [];
            foreach ($this->conexion->fetchAllNumeric('SELECT k."CON_Consumible", '
                .'MAX(k."KDX_Saldo") KEEP (DENSE_RANK LAST ORDER BY k."KDX_Fecha", k."KDX_Evento"), '
                .'MAX(k."KDX_Saldo_Valor") KEEP (DENSE_RANK LAST ORDER BY k."KDX_Fecha", k."KDX_Evento") '
                .'FROM "INV_KARDEX" k JOIN "INV_CONSUMIBLE" c ON c."CON_Consumible" = k."CON_Consumible" '
                .'WHERE k."KDX_Fecha" <= :momento AND k."KDX_Saldo" IS NOT NULL AND '.$filtro.' GROUP BY k."CON_Consumible"',
                [...$base, 'momento' => $momento]) as [$consumible, $cantidad, $valor]) {
                $porConsumible[(int) $consumible] = [(int) $cantidad, (string) ($valor ?? '0')];
            }

            return $porConsumible;
        };
        $iniciales = $saldos($inicio);
        $finales = $saldos($fin);
        $movimientos = [];
        foreach ($this->conexion->fetchAllNumeric('SELECT k."CON_Consumible", k."KDX_Tipo", NVL(SUM(k."KDX_Cantidad"), 0), NVL(SUM(ABS(k."KDX_Cantidad") * NVL(k."KDX_Costo", 0)), 0) '
            .'FROM "INV_KARDEX" k JOIN "INV_CONSUMIBLE" c ON c."CON_Consumible" = k."CON_Consumible" '
            ."WHERE k.\"KDX_Fecha\" > :i AND k.\"KDX_Fecha\" <= :f AND k.\"KDX_Tipo\" IN ('CONSUMIBLE_ENTRADA', 'CONSUMIBLE_SALIDA', 'CONSUMIBLE_AJUSTE') AND {$filtro} "
            .'GROUP BY k."CON_Consumible", k."KDX_Tipo"', [...$base, 'i' => $inicio, 'f' => $fin]) as [$consumible, $tipo, $cant, $valor]) {
            $movimientos[(int) $consumible][$tipo] = [(int) $cant, (string) $valor];
        }

        $filas = [];
        foreach ($this->conexion->fetchAllAssociative('SELECT c."CON_Consumible", c."CON_Nombre", c."CON_Unidad", c."SED_Sede", c."CON_Moneda" FROM "INV_CONSUMIBLE" c WHERE '
            .$filtro.' ORDER BY c."CON_Nombre"', $base) as $c) {
            $id = (int) $c['CON_Consumible'];
            [$iniCant, $iniVal] = $iniciales[$id] ?? [0, '0'];
            [$finCant, $finVal] = $finales[$id] ?? [0, '0'];
            $mov = [...['CONSUMIBLE_ENTRADA' => [0, '0'], 'CONSUMIBLE_SALIDA' => [0, '0'], 'CONSUMIBLE_AJUSTE' => [0, '0']], ...($movimientos[$id] ?? [])];
            if (0 === $iniCant && 0 === $finCant && 0 === $mov['CONSUMIBLE_ENTRADA'][0] && 0 === $mov['CONSUMIBLE_SALIDA'][0] && 0 === $mov['CONSUMIBLE_AJUSTE'][0]) {
                continue;
            }
            $filas[] = ['CON_Consumible' => (int) $c['CON_Consumible'], 'nombre' => $c['CON_Nombre'], 'unidad' => $c['CON_Unidad'],
                'SED_Sede' => null === $c['SED_Sede'] ? null : (int) $c['SED_Sede'], 'moneda' => $c['CON_Moneda'],
                'inicial_cantidad' => $iniCant, 'inicial_valor' => self::dos($iniVal), 'entradas_cantidad' => $mov['CONSUMIBLE_ENTRADA'][0],
                'entradas_valor' => self::dos($mov['CONSUMIBLE_ENTRADA'][1]), 'salidas_cantidad' => $mov['CONSUMIBLE_SALIDA'][0],
                'salidas_valor' => self::dos($mov['CONSUMIBLE_SALIDA'][1]), 'ajustes_cantidad' => $mov['CONSUMIBLE_AJUSTE'][0],
                'final_cantidad' => $finCant, 'final_valor' => self::dos($finVal)];
        }

        return $filas;
    }

    /** @return list<array<string, mixed>> */
    private function licencias(string $fin): array
    {
        return array_map(static fn (array $f): array => ['software' => $f[0], 'cantidad' => (int) $f[1], 'costo' => null === $f[2] ? null : self::dos((string) $f[2]),
            'moneda' => $f[3], 'vencimiento' => null === $f[4] ? null : substr((string) $f[4], 0, 10)],
            $this->conexion->fetchAllNumeric('SELECT s."SOF_Nombre", l."LIC_Cantidad_Total", l."LIC_Costo", l."LIC_Moneda", l."LIC_Fecha_Vencimiento" FROM "INV_LICENCIA" l '
                ."JOIN \"INV_SOFTWARE\" s ON s.\"SOF_Software\" = l.\"SOF_Software\" WHERE l.\"LIC_Fecha_Vencimiento\" IS NULL OR l.\"LIC_Fecha_Vencimiento\" >= TO_DATE(:f, 'YYYY-MM-DD') "
                .'ORDER BY s."SOF_Nombre"', ['f' => $fin]));
    }

    /** @return list<array<string, mixed>> */
    private function mantenimiento(string $inicio, string $fin, ?int $sede): array
    {
        [$alcance, $pa] = $this->alcance->lectura('INV_ACTIVO', 'a');

        return array_map(static fn (array $f): array => ['SED_Sede' => null === $f[0] ? null : (int) $f[0], 'moneda' => $f[1], 'tickets' => (int) $f[2], 'valor' => self::dos((string) $f[3])],
            $this->conexion->fetchAllNumeric('SELECT a."SED_Sede", m."MAN_Moneda", COUNT(*), SUM(m."MAN_Costo_Total") FROM "INV_MANTENIMIENTO" m JOIN "INV_ACTIVO" a ON a."ACT_Activo" = m."ACT_Activo" '
                .'WHERE m."MAN_Fecha_Cierre" > :i AND m."MAN_Fecha_Cierre" <= :f AND '.$alcance.(null === $sede ? '' : ' AND a."SED_Sede" = :sede')
                .' GROUP BY a."SED_Sede", m."MAN_Moneda"', [...$pa, 'i' => $inicio, 'f' => $fin, ...(null === $sede ? [] : ['sede' => $sede])]));
    }
}

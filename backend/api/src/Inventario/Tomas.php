<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Inventario\Infrastructure\Kardex;
use App\Db\Transaccion;
use App\Dominio\Ident;
use App\Dominio\Reloj;
use App\Dominio\ErrorDominio;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\Alcance;
use App\Inventario\Infrastructure\DatosActivos;
use App\Inventario\Infrastructure\TomasStore;

/**
 * Toma de inventario físico (conciliación) por sede o área: cada lectura dice al
 * instante qué es el equipo y si está donde debería; al cerrar, lo esperado que
 * no se leyó queda como FALTANTE (con su seguimiento) y los hallazgos pasan al kardex.
 */
final readonly class Tomas
{
    public function __construct(
        private TomasStore $datos,
        private DatosActivos $activosDatos,
        private Alcance $alcance,
        private Kardex $kardex,
        private EstadosActivo $estados,
        private Faltantes $faltantes,
        private GobiernoRepositorio $gobierno,
        private Transaccion $transaccion,
        private \Psr\Log\LoggerInterface $logger,
        private \App\Ubicacion\Bodegas $bodegas,
    ) {
    }

    /** Sobre esta cantidad de activos esperados, la toma se cierra en segundo plano. */
    private const int UMBRAL_SEGUNDO_PLANO = 500;

    /**
     * @param array<string, mixed> $t
     *
     * @return array<string, mixed> TomaResponse
     */
    private static function aApi(array $t): array
    {
        return ['TOM_Toma' => (int) $t['TOM_Toma'], 'SED_Sede' => (int) $t['SED_Sede'], 'ARE_Area' => null === $t['ARE_Area'] ? null : (int) $t['ARE_Area'],
            'TOM_Estado' => $t['TOM_Estado'], 'TOM_Fecha_Inicio' => Reloj::iso(Reloj::desdeBd((string) $t['TOM_Fecha_Inicio'])),
            'TOM_Fecha_Cierre' => Reloj::iso(Reloj::desdeBd($t['TOM_Fecha_Cierre'])), 'TOM_Observacion' => $t['TOM_Observacion'],
            'USU_Usuario' => null === $t['USU_Usuario'] ? null : Ident::aTexto((string) $t['USU_Usuario']),
            'TOM_Resumen' => null === $t['TOM_Resumen'] || 'CERRANDO' === $t['TOM_Estado'] ? null : json_decode((string) $t['TOM_Resumen'], true)];
    }

    /** @return array<string, mixed> */
    private function fila(int $id, bool $bloquear = false): array
    {
        $t = $this->datos->porId($id, $bloquear);

        return false === $t ? throw ErrorDominio::noEncontrado('INVENTORY_COUNT_NOT_FOUND') : $t;
    }

    /** @return list<array<string, mixed>> */
    public function listar(): array
    {
        return array_map(self::aApi(...), $this->datos->visibles());
    }

    /** @return array<string, mixed> */
    public function crear(int $sede, ?int $area, ?string $observacion, string $usuario, ?string $ip): array
    {
        // Dos aperturas simultáneas pasan las dos la comprobación de abajo: el índice único UIX_TOMA_ABIERTA
        // deja entrar una y la otra recibe el mismo INVENTORY_COUNT_ALREADY_OPEN.
        return $this->transaccion->ejecutarUnica(function () use ($sede, $area, $observacion, $usuario, $ip): array {
            $sede = (int) $this->alcance->exigirSede($sede);
            if (null !== $area) {
                $sedeArea = $this->activosDatos->sedeDeArea($area);
                if (false === $sedeArea && !$this->activosDatos->existeArea($area)) {
                    throw ErrorDominio::noEncontrado('AREA_NOT_FOUND');
                }
                if ((int) $sedeArea !== $sede) {
                    throw ErrorDominio::invalido('AREA_NOT_IN_SEDE');
                }
            }
            $abierta = $this->datos->abiertaEn($sede, $area);
            if (false !== $abierta) {
                throw ErrorDominio::conflicto("INVENTORY_COUNT_ALREADY_OPEN:{$abierta}");
            }
            $id = (int) $this->datos->insertar('INV_TOMA_INVENTARIO', ['SED_Sede' => $sede, 'ARE_Area' => $area, 'TOM_Estado' => 'ABIERTA',
                'TOM_Fecha_Inicio' => Reloj::aBd(Reloj::ahora()), 'TOM_Observacion' => $observacion, 'USU_Usuario' => $usuario], 'TOM_Toma');
            $this->gobierno->registrarAuditoria('INVENTORY_COUNT_OPEN', 'INV_TOMA_INVENTARIO', ['toma' => $id, 'sede' => $sede, 'area' => $area], $usuario, $ip, sedeId: $sede);

            return self::aApi($this->fila($id));
        }, ErrorDominio::conflicto('INVENTORY_COUNT_ALREADY_OPEN'));
    }

    /**
     * Activos que el sistema dice que están en la sede (o el área) de la toma.
     *
     * @param array<string, mixed> $t
     *
     * @return list<array<string, mixed>>
     */
    private function esperados(array $t): array
    {
        // Un activo por completar aún no tiene serie ni custodia: no se espera en la toma.
        return $this->datos->esperados((int) $t['SED_Sede'], null === $t['ARE_Area'] ? null : (int) $t['ARE_Area'], $this->estados->idDe(EstadosActivo::BAJA));
    }

    /** @return list<array<string, mixed>> */
    private function lecturas(int $toma): array
    {
        return $this->datos->lecturasDe($toma);
    }

    /**
     * @param array<string, mixed> $l
     *
     * @return array<string, mixed> LecturaResponse
     */
    private static function lecturaAApi(array $l): array
    {
        return ['TLE_Lectura' => (int) $l['TLE_Lectura'], 'TLE_Codigo_Leido' => $l['TLE_Codigo_Leido'],
            'ACT_Activo' => null === $l['ACT_Activo'] ? null : Ident::aTexto((string) $l['ACT_Activo']), 'TLE_Resultado' => $l['TLE_Resultado'],
            'ARE_Area' => null === $l['ARE_Area'] ? null : (int) $l['ARE_Area'], 'TLE_Fecha' => Reloj::iso(Reloj::desdeBd((string) $l['TLE_Fecha'])),
            'TLE_Observacion' => $l['TLE_Observacion']];
    }

    /**
     * Lectura de un código (interno o de serie): resultado inmediato y avance.
     *
     * @return array<string, mixed> LecturaResultado
     */
    public function leer(int $tomaId, string $codigo, ?int $area, ?string $observacion, string $usuario): array
    {
        return $this->transaccion->ejecutar(function () use ($tomaId, $codigo, $area, $observacion, $usuario): array {
            $t = $this->fila($tomaId, true);
            if ('ABIERTA' !== $t['TOM_Estado']) {
                throw ErrorDominio::conflicto('INVENTORY_COUNT_NOT_OPEN');
            }
            // El área donde se leyó es de la sede de la toma: si no, el cierre podría dejar un equipo con sede y área de sedes distintas.
            if (null !== $area) {
                $sedeArea = $this->activosDatos->sedeDeArea($area);
                if (false === $sedeArea && !$this->activosDatos->existeArea($area)) {
                    throw ErrorDominio::noEncontrado('AREA_NOT_FOUND');
                }
                if ((int) $sedeArea !== (int) $t['SED_Sede']) {
                    throw ErrorDominio::invalido('AREA_NOT_IN_SEDE');
                }
            }
            $codigo = trim($codigo);
            // Se busca en toda la empresa: un equipo de otra sede también es un hallazgo.
            $activo = $this->datos->activoPorCodigo($codigo, (int) $t['SED_Sede']);
            $activo = false === $activo ? null : $activo;
            $baja = $this->estados->idDe(EstadosActivo::BAJA);
            $areaLectura = $area ?? (null === $t['ARE_Area'] ? null : (int) $t['ARE_Area']);
            $id = null === $activo ? null : (string) $activo['ACT_Activo'];
            $ubicacion = null === $activo || null === $activo['ARE_Area_Ubicacion'] ? null : (int) $activo['ARE_Area_Ubicacion'];
            $resultado = match (true) {
                null === $activo => 'NO_REGISTRADO',
                $this->datos->yaLeido($tomaId, (string) $id) => 'REPETIDO',
                null !== $baja && (int) $activo['EOP_Estado_Operativo'] === $baja => 'DE_BAJA',
                (int) $activo['SED_Sede'] !== (int) $t['SED_Sede'] => 'OTRA_SEDE',
                null !== $areaLectura && null !== $ubicacion && $ubicacion !== $areaLectura => 'OTRA_UBICACION',
                null !== $t['ARE_Area'] && $ubicacion !== (int) $t['ARE_Area'] => 'OTRA_UBICACION',
                default => 'ENCONTRADO',
            };
            $lectura = (int) $this->datos->insertar('INV_TOMA_LECTURA', ['TOM_Toma' => $tomaId, 'TLE_Codigo_Leido' => mb_substr($codigo, 0, 100),
                'ACT_Activo' => $id, 'TLE_Resultado' => $resultado, 'ARE_Area' => $areaLectura, 'TLE_Fecha' => Reloj::aBd(Reloj::ahora()),
                'TLE_Observacion' => $observacion, 'USU_Usuario' => $usuario], 'TLE_Lectura');
            if (null !== $id && \in_array($resultado, ['ENCONTRADO', 'OTRA_UBICACION'], true)) {
                $this->faltantes->resolverPorLectura($id, $tomaId, $usuario);
            }
            // El avance se cuenta en la base (incluye la lectura recién guardada): recargar todas las lecturas y
            // todos los activos esperados en cada escaneo hacía cada lectura más lenta en tomas de miles de activos.
            $avance = $this->datos->avance($tomaId, (int) $t['SED_Sede'], null === $t['ARE_Area'] ? null : (int) $t['ARE_Area'], $baja);
            // De otra sede solo se informa el código (no sus datos: fuera del alcance).
            $visible = null !== $activo && 'OTRA_SEDE' !== $resultado;
            $fila = $this->datos->lectura($lectura) ?: throw new \LogicException('La lectura recién registrada no se encuentra.');

            return [...self::lecturaAApi($fila), 'ACT_Activo' => $visible ? Ident::aTexto((string) $id) : null,
                'activo_codigo' => $activo['ACT_Codigo_Interno'] ?? null, 'activo_descripcion' => $visible ? $activo['ACT_Hostname'] : null,
                'mensaje' => $resultado, 'esperados' => $avance['esperados'], 'leidos' => $avance['leidos']];
        });
    }

    /**
     * @param array<string, mixed> $t
     *
     * @return array<string, mixed>
     */
    private function resumen(array $t): array
    {
        if ('CERRADA' === $t['TOM_Estado'] && null !== $t['TOM_Resumen']) {
            return json_decode((string) $t['TOM_Resumen'], true) ?: [];
        }
        $esperados = $this->esperados($t);
        $lecturas = $this->lecturas((int) $t['TOM_Toma']);
        $leidos = [];
        foreach ($lecturas as $l) {
            if (null !== $l['ACT_Activo'] && 'REPETIDO' !== $l['TLE_Resultado']) {
                $leidos[(string) $l['ACT_Activo']] = true;
            }
        }
        $lista = static fn (string $r): array => array_values(array_map(static fn (array $l): array => ['codigo' => $l['TLE_Codigo_Leido'],
            'activo' => null === $l['ACT_Activo'] ? null : Ident::aTexto((string) $l['ACT_Activo']), 'area' => null === $l['ARE_Area'] ? null : (int) $l['ARE_Area']],
            array_filter($lecturas, static fn (array $l): bool => $l['TLE_Resultado'] === $r)));
        $faltantes = array_values(array_map(static fn (array $a): array => ['codigo' => $a['ACT_Codigo_Interno'], 'activo' => Ident::aTexto((string) $a['ACT_Activo']),
            'area' => null === $a['ARE_Area_Ubicacion'] ? null : (int) $a['ARE_Area_Ubicacion']],
            array_filter($esperados, static fn (array $a): bool => !isset($leidos[(string) $a['ACT_Activo']]))));
        $n = \count($esperados);

        return ['esperados' => $n, 'leidos' => \count($lecturas), 'encontrados' => \count($lista('ENCONTRADO')),
            'avance_pct' => $n > 0 ? round(100 * ($n - \count($faltantes)) / $n, 1) : 100.0, 'faltantes' => $faltantes,
            'otra_ubicacion' => $lista('OTRA_UBICACION'), 'otra_sede' => $lista('OTRA_SEDE'), 'de_baja' => $lista('DE_BAJA'),
            'no_registrados' => $lista('NO_REGISTRADO'), 'repetidos' => \count($lista('REPETIDO'))];
    }

    /** @return array<string, mixed> TomaDetalle */
    public function detalle(int $id): array
    {
        $t = $this->fila($id);

        return [...self::aApi($t), 'resumen' => $this->resumen($t), 'lecturas' => array_map(self::lecturaAApi(...), $this->lecturas($id))];
    }

    /** @return array<string, mixed> */
    public function cerrar(int $id, bool $actualizarUbicacion, string $usuario, ?string $ip): array
    {
        $this->transaccion->ejecutar(function () use ($id, $actualizarUbicacion, $usuario, $ip): void {
            $t = $this->fila($id, true);
            if ('ABIERTA' !== $t['TOM_Estado']) {
                throw ErrorDominio::conflicto('INVENTORY_COUNT_NOT_OPEN');
            }
            // Una toma grande no retiene la petición: el worker la cierra y la pantalla muestra el avance.
            if (\count($this->esperados($t)) > self::UMBRAL_SEGUNDO_PLANO) {
                $this->datos->marcarCerrando($id, ['actualizar_ubicacion' => $actualizarUbicacion, 'usuario' => $usuario, 'ip' => $ip]);

                return;
            }
            $this->aplicarCierre($t, $id, $actualizarUbicacion, $usuario, $ip);
        });

        return $this->detalle($id);
    }

    /** Worker: cierra las tomas en CERRANDO. Si una falla, queda en CERRANDO y se reintenta en la siguiente pasada. */
    public function cerrarPendientes(): int
    {
        $cerradas = 0;
        foreach ($this->datos->enCierre() as $id) {
            $id = (int) $id;
            try {
                $this->transaccion->ejecutar(function () use ($id, &$cerradas): void {
                    $t = $this->fila($id, true);
                    if ('CERRANDO' !== $t['TOM_Estado']) {
                        return;
                    }
                    $pedido = json_decode((string) $t['TOM_Resumen'], true) ?: [];
                    $this->aplicarCierre($t, $id, true === ($pedido['actualizar_ubicacion'] ?? false), (string) $pedido['usuario'], $pedido['ip'] ?? null);
                    ++$cerradas;
                });
            } catch (\Throwable $e) {
                $this->logger->error('toma.cierre_fallido', ['toma' => $id, 'error' => $e::class]);
            }
        }

        return $cerradas;
    }

    /** @param array<string, mixed> $t */
    private function aplicarCierre(array $t, int $id, bool $actualizarUbicacion, string $usuario, ?string $ip): void
    {
        {
            $resumen = $this->resumen($t);
            $sede = (int) $t['SED_Sede'];
            $documento = ['TOMA_INVENTARIO', (string) $id];
            foreach ($resumen['faltantes'] as $f) {
                $this->kardex->registrar('INVENTARIO_FISICO', activoId: Ident::aHex($f['activo']), referencia: $f['codigo'], origen: ['sede' => $sede, 'area' => $f['area']],
                    documento: $documento, usuario: $usuario, motivo: 'No se encontró en la toma de inventario', detalle: ['resultado' => 'FALTANTE']);
            }
            foreach (['otra_ubicacion', 'de_baja'] as $clave) {
                foreach ($resumen[$clave] as $f) {
                    if (null === $f['activo']) {
                        continue;
                    }
                    $hex = Ident::aHex($f['activo']);
                    $ahora = $this->datos->activoPorCodigo((string) $f['codigo'], $sede);
                    $antes = false === $ahora || null === $ahora['ARE_Area_Ubicacion'] ? null : (int) $ahora['ARE_Area_Ubicacion'];
                    $this->kardex->registrar('INVENTARIO_FISICO', activoId: $hex, referencia: $f['codigo'], origen: ['sede' => $sede, 'area' => $antes],
                        destino: ['sede' => $sede, 'area' => $f['area']], documento: $documento, usuario: $usuario, detalle: ['resultado' => strtoupper($clave)],
                        motivo: 'otra_ubicacion' === $clave ? 'Encontrado en otra área' : 'Figura de baja y apareció');
                    if ('otra_ubicacion' === $clave && $actualizarUbicacion && null !== $f['area'] && false !== $ahora
                        && $this->reubicable($ahora, (int) $f['area'], $sede)) {
                        $this->datos->ubicarActivo($hex, (int) $f['area']);
                    } elseif ('otra_ubicacion' === $clave && $actualizarUbicacion) {
                        $resumen['no_reubicados'][] = $f['codigo'];
                    }
                }
            }
            $resumen['ubicaciones_actualizadas'] = $actualizarUbicacion;
            // Lo que no apareció queda para investigar (Tomas → Faltantes).
            $resumen['faltantes_nuevos'] = $this->faltantes->registrarDeToma($id, $sede, array_values(array_map(static fn (array $f): string => Ident::aHex($f['activo']), $resumen['faltantes'])));
            $this->datos->cerrar($id, $resumen, Reloj::ahora());
            $this->gobierno->registrarAuditoria('INVENTORY_COUNT_CLOSE', 'INV_TOMA_INVENTARIO', ['toma' => $id, 'esperados' => $resumen['esperados'],
                'faltantes' => \count($resumen['faltantes']), 'otra_ubicacion' => \count($resumen['otra_ubicacion']), 'no_registrados' => \count($resumen['no_registrados'])],
                $usuario, $ip, sedeId: $sede);
        }
    }

    /**
     * El cierre solo corrige la ubicación de lo que está en bodega y se encontró en otra bodega de la sede. Lo asignado
     * sigue a su custodia y lo instalado a su instalación (se mueven con su operación); lo de baja no tiene área; y un
     * equipo en bodega hallado en una oficina se queda como hallazgo, no pasa a «en bodega» en la oficina.
     *
     * @param array<string, mixed> $activo fila actual (EOP_Estado_Operativo, SED_Sede, ACT_Activo_Padre…)
     */
    private function reubicable(array $activo, int $area, int $sede): bool
    {
        if ((int) $activo['SED_Sede'] !== $sede || null !== ($activo['ACT_Activo_Padre'] ?? null)) {
            return false;
        }
        if (EstadosActivo::BODEGA !== $this->estados->canonicoDeId((int) $activo['EOP_Estado_Operativo'])) {
            return false;
        }
        $destino = $this->bodegas->ubicacion($area);

        return null !== $destino && $destino['bodega'] && $destino['sede'] === $sede;
    }

    /**
     * Devuelve a «abierta» una toma cuyo cierre en segundo plano no termina. El cierre es una sola transacción: si no acabó,
     * no aplicó nada. Si el worker la termina antes, ya no está cerrándose y se rechaza.
     *
     * @return array<string, mixed>
     */
    public function reabrir(int $id, string $usuario, ?string $ip): array
    {
        return $this->transaccion->ejecutar(function () use ($id, $usuario, $ip): array {
            $t = $this->fila($id, true);
            if ('CERRANDO' !== $t['TOM_Estado']) {
                throw ErrorDominio::conflicto('INVENTORY_COUNT_NOT_CLOSING');
            }
            $this->datos->volverAAbierta($id);
            $this->gobierno->registrarAuditoria('INVENTORY_COUNT_REOPEN', 'INV_TOMA_INVENTARIO', ['toma' => $id], $usuario, $ip, sedeId: (int) $t['SED_Sede']);

            return self::aApi($this->fila($id));
        });
    }

    /** @return array<string, mixed> */
    public function anular(int $id, string $usuario, ?string $ip): array
    {
        return $this->transaccion->ejecutar(function () use ($id, $usuario, $ip): array {
            $t = $this->fila($id, true);
            if ('ABIERTA' !== $t['TOM_Estado']) {
                throw ErrorDominio::conflicto('INVENTORY_COUNT_NOT_OPEN');
            }
            $this->datos->anular($id, Reloj::ahora());
            $this->gobierno->registrarAuditoria('INVENTORY_COUNT_CANCEL', 'INV_TOMA_INVENTARIO', ['toma' => $id], $usuario, $ip, sedeId: (int) $t['SED_Sede']);

            return self::aApi($this->fila($id));
        });
    }
}

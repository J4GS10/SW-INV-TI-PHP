<?php

declare(strict_types=1);

namespace App\Inventario;

use App\Inventario\Infrastructure\Kardex;
use App\Crud\Esquema;
use App\Db\Transaccion;
use App\Dominio\Ident;
use App\Dominio\ErrorDominio;
use App\Repositorio\GobiernoRepositorio;
use App\Inventario\Infrastructure\DatosActivos;

/**
 * Edición en lote: ubicación (área), costo y moneda, garantía, proveedor y
 * factura, y especificaciones para varios activos. Todo en una transacción: si
 * un activo no admite el cambio, nada se aplica (BATCH_ITEM_FAILED:<código>:<motivo>).
 * La respuesta trae los valores anteriores para «Deshacer» (…/lote/restaurar).
 */
final readonly class EdicionLote
{
    public const array CAMPOS = ['ARE_Area_Ubicacion', 'ACT_Costo', 'ACT_Moneda', 'ACT_Fin_Garantia', 'PRV_Proveedor', 'ACT_Factura'];

    public function __construct(
        private DatosActivos $datos,
        private Activos $activos,
        private Kardex $kardex,
        private GobiernoRepositorio $gobierno,
        private Transaccion $transaccion,
        private \App\Catalogo\SpecificationRules $specificationRules,
        private EstadosActivo $estados,
        private \App\Ubicacion\Bodegas $bodegas,
    ) {
    }

    /**
     * @param list<array{0: string, 1: array<string, mixed>}> $items [activo hex, cambios (solo los enviados; `especificaciones` aparte)]
     *
     * @return array{total: int, anteriores: list<array<string, mixed>>}
     */
    public function aplicar(array $items, string $usuario, ?string $ip, string $accion = 'UPDATE_BATCH'): array
    {
        return $this->transaccion->ejecutar(function () use ($items, $usuario, $ip, $accion): array {
            $this->activos->bloquearEnOrden(array_column($items, 0));
            $anteriores = [];
            $codigos = [];
            $todos = [];
            $existentes = $this->referenciasExistentes($items);
            foreach ($items as [$id, $cambios]) {
                $activo = $this->activos->fila($id) ?? throw ErrorDominio::noEncontrado('BATCH_ITEM_FAILED:'.Ident::aTexto($id).':ASSET_NOT_FOUND');
                $campos = array_intersect_key($cambios, array_flip(self::CAMPOS));
                $todos = [...$todos, ...array_keys($cambios)];
                try {
                    $this->validar($activo, $campos, $existentes['proveedores']);
                    $previos = [];
                    $diferencias = [];
                    foreach ($campos as $c => $nuevo) {
                        $previos[$c] = self::valor($c, $activo[$c]);
                        if ($previos[$c] !== $nuevo) {
                            $diferencias[$c] = [$previos[$c], $nuevo];
                        }
                    }
                    if ([] !== $campos) {
                        $this->activos->escribirCambios($id, $campos);
                    }
                    if ([] !== $diferencias) {
                        $this->kardex->registrar('CAMBIO_ESTADO', activo: $activo, usuario: $usuario, motivo: 'Edición en lote', detalle: ['campos' => $diferencias]);
                    }
                    $specs = $this->especificaciones($activo, $cambios['especificaciones'] ?? [], $usuario, $existentes['especificaciones']);
                } catch (ErrorDominio $e) {
                    throw new ErrorDominio($e->motivo, "BATCH_ITEM_FAILED:{$activo['ACT_Codigo_Interno']}:".explode(':', $e->detalle)[0]);
                }
                $codigos[] = $activo['ACT_Codigo_Interno'];
                $previo = array_intersect_key($previos, $diferencias);
                if ([] !== $specs) {
                    $previo['especificaciones'] = $specs;
                }
                $anteriores[] = ['ACT_Activo' => Ident::aTexto($id), 'codigo' => $activo['ACT_Codigo_Interno'], 'cambios' => (object) $previo];
            }
            $todos = array_values(array_unique($todos));
            sort($todos);
            $this->gobierno->registrarAuditoria($accion, 'INV_ACTIVO', ['activos' => $codigos, 'campos' => $todos], $usuario, $ip);

            return ['total' => \count($codigos), 'anteriores' => $anteriores];
        });
    }

    /** Valor actual en el formato de la API (para comparar y para «Deshacer»). */
    private static function valor(string $campo, mixed $v): mixed
    {
        return match (true) {
            null === $v => null,
            'ACT_Costo' === $campo => Esquema::decimal((string) $v, 2),
            'ACT_Fin_Garantia' === $campo => substr((string) $v, 0, 10),
            \in_array($campo, ['ARE_Area_Ubicacion', 'PRV_Proveedor'], true) => (int) $v,
            default => (string) $v,
        };
    }

    /**
     * Proveedores y tipos de especificación que nombra el lote, comprobados de una vez (dos consultas,
     * sea cual sea el número de activos): cada activo solo mira si el suyo está en la lista.
     *
     * @param list<array{0: string, 1: array<string, mixed>}> $items
     *
     * @return array{proveedores: array<int, true>, especificaciones: array<int, true>}
     */
    private function referenciasExistentes(array $items): array
    {
        $proveedores = [];
        $tipos = [];
        foreach ($items as [, $cambios]) {
            if (null !== ($cambios['PRV_Proveedor'] ?? null)) {
                $proveedores[] = (int) $cambios['PRV_Proveedor'];
            }
            foreach ($cambios['especificaciones'] ?? [] as $s) {
                $tipos[] = (int) $s['TES_Tipo_Especificacion'];
            }
        }

        return [
            'proveedores' => array_fill_keys([] === $proveedores ? [] : $this->datos->proveedoresExistentes($proveedores), true),
            'especificaciones' => array_fill_keys([] === $tipos ? [] : $this->datos->tiposEspecificacionExistentes($tipos), true),
        ];
    }

    /**
     * @param array<string, mixed> $activo
     * @param array<string, mixed> $campos
     * @param array<int, true>     $proveedores los que existen (referenciasExistentes)
     */
    private function validar(array $activo, array $campos, array $proveedores): void
    {
        // Ningún equipo queda sin dónde está: el área no se vacía (solo la baja lo deja sin área).
        if (\array_key_exists('ARE_Area_Ubicacion', $campos) && null === $campos['ARE_Area_Ubicacion']) {
            throw ErrorDominio::invalido('ASSET_LOCATION_REQUIRED');
        }
        if (null !== ($campos['ARE_Area_Ubicacion'] ?? null)) {
            $area = (int) $campos['ARE_Area_Ubicacion'];
            if (null !== $activo['ACT_Activo_Padre']) {
                throw ErrorDominio::invalido('COMPONENT_FOLLOWS_ITS_ASSET');
            }
            $sede = $this->datos->sedeDeArea($area);
            if (false === $sede) {
                if (!$this->datos->existeArea($area)) {
                    throw ErrorDominio::noEncontrado('AREA_NOT_FOUND');
                }
                $sede = null;
            }
            if (null !== $activo['SED_Sede'] && (null === $sede ? null : (int) $sede) !== (int) $activo['SED_Sede']) {
                throw ErrorDominio::invalido('ASSET_AREA_OTHER_SITE');
            }
            // Asignado: su ubicación la da la custodia (se cambia transfiriéndolo).
            if (null !== $this->activos->movimientoVigente((string) $activo['ACT_Activo'])) {
                throw ErrorDominio::invalido('ASSET_LOCATION_FOLLOWS_CUSTODY');
            }
            $estado = $this->estados->canonicoDeId((int) $activo['EOP_Estado_Operativo']);
            if (EstadosActivo::BAJA === $estado) {
                throw ErrorDominio::invalido('DECOMMISSIONED_ASSET_HAS_NO_LOCATION');
            }
            // De uso general: su área se cambia reinstalándolo, con su responsable.
            if (EstadosActivo::INSTALADO === $estado) {
                throw ErrorDominio::invalido('ASSET_LOCATION_FOLLOWS_INSTALLATION');
            }
            // En bodega: solo pasa a otra bodega de su sede.
            if (EstadosActivo::BODEGA === $estado && null !== $sede) {
                $this->bodegas->paraEquipo((int) $sede, $area);
            }
        }
        if (null !== ($campos['ACT_Fin_Garantia'] ?? null) && null !== $activo['ACT_Fecha_Compra']
            && $campos['ACT_Fin_Garantia'] < substr((string) $activo['ACT_Fecha_Compra'], 0, 10)) {
            throw ErrorDominio::invalido('WARRANTY_DATE_CANNOT_BE_BEFORE_PURCHASE_DATE');
        }
        if (null !== ($campos['PRV_Proveedor'] ?? null)
            && !isset($proveedores[(int) $campos['PRV_Proveedor']])) {
            throw ErrorDominio::noEncontrado('SUPPLIER_NOT_FOUND');
        }
    }

    /**
     * Aplica las especificaciones y devuelve sus valores anteriores.
     *
     * @param array<string, mixed>                                      $activo
     * @param list<array{TES_Tipo_Especificacion: int, valor: ?string}> $specs
     * @param array<int, true>                                          $tipos los que existen (referenciasExistentes)
     *
     * @return list<array{TES_Tipo_Especificacion: int, valor: ?string}>
     */
    private function especificaciones(array $activo, array $specs, string $usuario, array $tipos): array
    {
        if ([] === $specs) {
            return [];
        }
        $anteriores = [];
        $detalle = [];
        foreach ($specs as $s) {
            $tipo = $s['TES_Tipo_Especificacion'];
            if (!isset($tipos[(int) $tipo])) {
                throw ErrorDominio::noEncontrado('SPECIFICATION_TYPE_NOT_FOUND');
            }
            $valor = trim((string) ($s['valor'] ?? ''));
            $valor = '' === $valor ? null : $this->specificationRules->normalizeForAsset((int) $activo['TAC_Tipo_Activo'], (int) $tipo, $valor, (string) $activo['ACT_Activo']);
            $actual = $this->datos->especificacionDe($activo['ACT_Activo'], $tipo);
            $antes = false === $actual ? null : $actual['ESP_Valor'];
            if ($antes === $valor) {
                continue;
            }
            $anteriores[] = ['TES_Tipo_Especificacion' => $tipo, 'valor' => $antes];
            $detalle[] = ['tipo' => $tipo, 'antes' => $antes, 'despues' => $valor];
            // Both empty was skipped above: without a value there is always a previous one to remove.
            if (null === $valor) {
                $this->datos->quitarEspecificacion($actual['ESP_Especificacion']);
            } elseif (false !== $actual) {
                $this->datos->cambiarEspecificacion($actual['ESP_Especificacion'], $valor);
            } else {
                $this->datos->agregarEspecificacion($activo['ACT_Activo'], $tipo, $valor);
            }
        }
        if ([] !== $detalle) {
            $this->kardex->registrar('ESPECIFICACION', activo: $activo, usuario: $usuario, motivo: 'Edición en lote', detalle: ['cambios' => $detalle]);
        }

        return $anteriores;
    }
}

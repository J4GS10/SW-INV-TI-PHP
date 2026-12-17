<?php

declare(strict_types=1);

namespace App\Adjuntos;

use App\Dominio\ExtraFunction;
use App\Dominio\Roles;

/**
 * A qué pertenece un adjunto. Cada adjunto hereda el permiso de su dueño: los del
 * activo, del inventario; los del ingreso, de Compras; los de la licencia (pueden
 * contener la activación), solo de los administradores; los de un evento del kardex
 * (evidencias del movimiento), de quien ve la trazabilidad.
 */
enum TipoDueno: string
{
    case Activo = 'activos';
    case Licencia = 'licencias';
    case Ingreso = 'ingresos';
    case Evento = 'eventos';

    public function columna(): string
    {
        return match ($this) {
            self::Activo => 'ACT_Activo',
            self::Licencia => 'LIC_Licencia',
            self::Ingreso => 'GRC_Goods_Receipt',
            self::Evento => 'KDX_Evento',
        };
    }

    /** Código 404 cuando el dueño no existe o no está en el alcance. */
    public function noEncontrado(): string
    {
        return match ($this) {
            self::Activo => 'ASSET_NOT_FOUND',
            self::Licencia => 'LICENSE_NOT_FOUND',
            self::Ingreso => 'GOODS_RECEIPT_NOT_FOUND',
            self::Evento => 'KARDEX_EVENT_NOT_FOUND',
        };
    }

    /** Categoría por defecto de una subida sin categoría. */
    public function categoriaPorDefecto(): string
    {
        return match ($this) {
            self::Ingreso => 'factura',
            self::Evento => 'foto',
            default => 'otro',
        };
    }

    /** @return list<string> roles que pueden descargar sus archivos */
    public function lectores(): array
    {
        return match ($this) {
            self::Activo => Roles::LECTURA_INVENTARIO,
            self::Licencia => [Roles::ADMIN_TI],
            // La hoja escaneada muestra precios: ni técnicos ni consulta.
            self::Ingreso => Roles::LECTURA_COMPRAS,
            // Quien ve la trazabilidad ve las evidencias de sus movimientos.
            self::Evento => Roles::LECTURA_INVENTARIO,
        };
    }

    /** @return list<ExtraFunction> funciones adicionales que también dejan descargarlos */
    public function functions(): array
    {
        return match ($this) {
            self::Activo, self::Evento => [ExtraFunction::ViewInventory],
            self::Licencia, self::Ingreso => [],
        };
    }

    /** @param array<string, mixed> $fila */
    public static function deFila(array $fila): self
    {
        return match (true) {
            null !== $fila['LIC_Licencia'] => self::Licencia,
            null !== ($fila['GRC_Goods_Receipt'] ?? null) => self::Ingreso,
            null !== ($fila['KDX_Evento'] ?? null) => self::Evento,
            default => self::Activo,
        };
    }
}

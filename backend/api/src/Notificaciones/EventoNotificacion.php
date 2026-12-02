<?php

declare(strict_types=1);

namespace App\Notificaciones;

/**
 * Eventos con reglas de destinatarios configurables. Los valores por defecto
 * reproducen a quién se enviaba cada correo antes de las reglas. Los correos de
 * seguridad (contraseñas, códigos 2FA) no son configurables.
 */
enum EventoNotificacion: string
{
    case ASIGNACION = 'asignacion';
    case DEVOLUCION = 'devolucion';
    case TRANSFERENCIA = 'transferencia';
    case BAJA = 'baja';
    case OFFBOARDING = 'offboarding';
    case MANTENIMIENTO_ABIERTO = 'mantenimiento_abierto';
    case MANTENIMIENTO_CERRADO = 'mantenimiento_cerrado';
    case STOCK_BAJO = 'stock_bajo';
    case GARANTIA_POR_VENCER = 'garantia_por_vencer';
    case RECEPCION_DIFERENCIAS = 'recepcion_diferencias';
    case INGRESO_REGISTRADO = 'ingreso_registrado';
    // Avisos de umbral (App\Alerts): llegan a quien los pidió en su perfil o por su rol.
    case TINTA_BAJA = 'tinta_baja';
    case LICENCIA_POR_AGOTAR = 'licencia_por_agotar';
    case LICENCIA_POR_VENCER = 'licencia_por_vencer';
    case PRESTAMO_VENCIDO = 'prestamo_vencido';
    case TICKET_ANTIGUO = 'ticket_antiguo';
    case DEPRECIACION_COMPLETA = 'depreciacion_completa';
    case FIN_DE_SOPORTE = 'fin_de_soporte';
    case EQUIPO_OBSOLETO = 'equipo_obsoleto';

    /**
     * Aviso de umbral: sus «afectados» son las personas que pidieron el aviso, así que siempre lo
     * reciben mientras la regla esté activa (la regla decide además las copias).
     */
    public function esAviso(): bool
    {
        return \in_array($this, [self::STOCK_BAJO, self::GARANTIA_POR_VENCER, self::TINTA_BAJA, self::LICENCIA_POR_AGOTAR, self::LICENCIA_POR_VENCER,
            self::PRESTAMO_VENCIDO, self::TICKET_ANTIGUO, self::DEPRECIACION_COMPLETA, self::FIN_DE_SOPORTE, self::EQUIPO_OBSOLETO], true);
    }

    /** Los avisos nuevos no copian a los administradores: llegan solo a quien los pidió. */
    private function copiaAdminsPorDefecto(): bool
    {
        return !$this->esAviso() || \in_array($this, [self::STOCK_BAJO, self::GARANTIA_POR_VENCER], true);
    }

    /** ¿La persona involucrada recibe el aviso por defecto? */
    public function notificaAfectadoPorDefecto(): bool
    {
        return match ($this) {
            self::ASIGNACION, self::DEVOLUCION, self::TRANSFERENCIA, self::MANTENIMIENTO_ABIERTO => true,
            default => false,
        };
    }

    public function reglaPorDefecto(): ReglaNotificacion
    {
        return new ReglaNotificacion($this, activa: true, notificarAfectado: $this->notificaAfectadoPorDefecto(),
            notificarJefe: false, copiarAdmins: $this->copiaAdminsPorDefecto());
    }
}

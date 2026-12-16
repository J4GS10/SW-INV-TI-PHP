import type { ItemAtencion } from '../../types/kardex';
import type { UserRole } from '../../types/auth';

/** A dónde lleva cada tipo de pendiente (y si sus elementos son activos). */
export const DESTINO: Record<string, { ruta: string; activos?: boolean }> = {
  ASIGNADO_SIN_CUSTODIO: { ruta: '/trazabilidad?vista=custodia', activos: true },
  ALMACEN_CON_CUSTODIO: { ruta: '/trazabilidad?vista=custodia', activos: true },
  BAJA_CON_CUSTODIA: { ruta: '/trazabilidad?vista=custodia', activos: true },
  APROBACION_PENDIENTE: { ruta: '/aprobaciones' },
  PERSONA_INACTIVA_CON_EQUIPOS: { ruta: '/trazabilidad?vista=custodia' },
  PRESTAMO_VENCIDO: { ruta: '/operaciones/movimientos?estado=vigente' },
  STOCK_BAJO: { ruta: '/consumibles?bajo=1' },
  INGRESO_POR_CONFIRMAR: { ruta: '/ingresos?estado=REGISTERED' },
  ACTIVO_POR_COMPLETAR: { ruta: '/ingresos/por-completar' },
  COMPONENTES_POR_REGISTRAR: { ruta: '/activos', activos: true },
  TICKET_ANTIGUO: { ruta: '/mantenimiento?estado=abierto' },
  GARANTIA_POR_VENCER: { ruta: '/compras/garantias', activos: true },
  LICENCIA_POR_VENCER: { ruta: '/software' },
  CUENTA_POR_CAMBIAR: { ruta: '/software' },
  CUENTA_SIN_ROTAR: { ruta: '/software' },
  CUPOS_AGOTADOS: { ruta: '/software' },
  DATOS_INCOMPLETOS: { ruta: '/activos' },
  FALTANTE_PENDIENTE: { ruta: '/inventario/tomas?vista=faltantes' },
  RESPONSABLE_INACTIVO: { ruta: '/activos', activos: true },
  INSUMOS_POR_RECLASIFICAR: { ruta: '/config/tipos' },
};

/** Pendientes cuya pantalla habitual no la abre ese rol: van a la que sí puede ver. */
const POR_ROL: Partial<Record<UserRole, Record<string, string>>> = {
  COMPRAS: { STOCK_BAJO: '/compras/stock' },
  AUDITOR: { INSUMOS_POR_RECLASIFICAR: '/activos' },
};

/** La lista completa de un pendiente, ya filtrada. */
export const rutaDeLista = (clave: string, rol?: UserRole | null): string =>
  (rol && POR_ROL[rol]?.[clave]) ?? DESTINO[clave]?.ruta ?? '/';

/** El caso concreto, listo para resolverlo (null: se abre la ficha del equipo). */
export function rutaDeCaso(clave: string, caso: Record<string, unknown>, rol?: UserRole | null): string | null {
  if (DESTINO[clave]?.activos) return null;
  const buscar = (ruta: string, texto: unknown) => `${ruta}${ruta.includes('?') ? '&' : '?'}q=${encodeURIComponent(String(texto ?? ''))}`;
  const lista = rutaDeLista(clave, rol);
  switch (clave) {
    case 'INGRESO_POR_CONFIRMAR': return `/ingresos/${String(caso.id)}`;
    case 'PRESTAMO_VENCIDO': return buscar('/operaciones/movimientos?estado=vigente', caso.codigo);
    // Sus equipos en custodia, cada uno con su botón «Devolver».
    case 'PERSONA_INACTIVA_CON_EQUIPOS': return buscar('/operaciones/movimientos?estado=vigente', caso.nombre);
    case 'TICKET_ANTIGUO': return `/mantenimiento?ver=${encodeURIComponent(String(caso.id))}`;
    case 'STOCK_BAJO': return lista.startsWith('/consumibles') ? buscar('/consumibles', caso.nombre) : lista;
    case 'INSUMOS_POR_RECLASIFICAR': return lista === '/activos' ? `/activos?tipo=${String(caso.id)}` : lista;
    case 'LICENCIA_POR_VENCER':
    case 'CUENTA_POR_CAMBIAR':
    case 'CUENTA_SIN_ROTAR':
    case 'CUPOS_AGOTADOS': return buscar('/software', caso.nombre);
    default: return lista;
  }
}

/**
 * «Mis pendientes». El servidor ya envía solo los del rol (ReportesService.atencion);
 * aquí solo se ordena: el administrador de TI ve primero las aprobaciones.
 */
export function pendientesDeRol(items: ItemAtencion[], rol?: UserRole | null): ItemAtencion[] {
  if (rol === 'ADMIN_TI') {
    return [...items].sort((a, b) => Number(b.clave === 'APROBACION_PENDIENTE') - Number(a.clave === 'APROBACION_PENDIENTE'));
  }
  return items;
}

/**
 * How many cases need attention: urgent and normal ones. Informative items are listed but not counted, so
 * the bell, the «Mis pendientes» card and the task cards always show the same number.
 */
export function porAtender(items: ItemAtencion[]): number {
  return items.filter((i) => i.severidad !== 'baja').reduce((total, i) => total + i.total, 0);
}

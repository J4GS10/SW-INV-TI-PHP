import { expect, test } from 'vitest';
import { NAVIGATION_ITEMS } from '../../router/navigation';
import type { UserRole } from '../../types/auth';
import { DESTINO, rutaDeCaso, rutaDeLista } from './atencion';

// Lo que el servidor manda a cada rol (Reportes::ATENCION_POR_ROL); TI recibe todo.
const POR_ROL: Partial<Record<UserRole, string[]>> = {
  ADMIN_TI: Object.keys(DESTINO),
  TECNICO: ['INGRESO_POR_CONFIRMAR', 'ACTIVO_POR_COMPLETAR', 'COMPONENTES_POR_REGISTRAR', 'TICKET_ANTIGUO', 'PRESTAMO_VENCIDO', 'ASIGNADO_SIN_CUSTODIO',
    'ALMACEN_CON_CUSTODIO', 'STOCK_BAJO', 'PERSONA_INACTIVA_CON_EQUIPOS', 'FALTANTE_PENDIENTE', 'RESPONSABLE_INACTIVO'],
  AUDITOR: ['ASIGNADO_SIN_CUSTODIO', 'COMPONENTES_POR_REGISTRAR', 'ALMACEN_CON_CUSTODIO', 'BAJA_CON_CUSTODIA', 'PERSONA_INACTIVA_CON_EQUIPOS', 'DATOS_INCOMPLETOS',
    'CUENTA_SIN_ROTAR', 'FALTANTE_PENDIENTE', 'INSUMOS_POR_RECLASIFICAR'],
  COMPRAS: ['STOCK_BAJO'],
};

const pantalla = (ruta: string) => NAVIGATION_ITEMS
  .filter((n) => ruta.split('?')[0] === n.path || ruta.split('?')[0].startsWith(`${n.path}/`))
  .sort((a, b) => b.path.length - a.path.length)[0];

test.each(Object.entries(POR_ROL))('every pending item of %s opens a screen that role can see', (rol, claves) => {
  for (const clave of claves) {
    const rutas = [rutaDeLista(clave, rol as UserRole), rutaDeCaso(clave, { id: 7, codigo: 'LAP-1', nombre: 'Ana' }, rol as UserRole)];
    for (const ruta of rutas) {
      if (ruta !== null) expect(pantalla(ruta)?.allowedRoles, `${clave} → ${ruta}`).toContain(rol);
    }
  }
});

test('a case opens the record itself, ready to be solved', () => {
  expect(rutaDeCaso('TICKET_ANTIGUO', { id: 'abc' })).toBe('/mantenimiento?ver=abc');
  expect(rutaDeCaso('PRESTAMO_VENCIDO', { codigo: 'LAP-00001' })).toBe('/operaciones/movimientos?estado=vigente&q=LAP-00001');
  expect(rutaDeCaso('PERSONA_INACTIVA_CON_EQUIPOS', { nombre: 'Ana López' })).toBe('/operaciones/movimientos?estado=vigente&q=Ana%20L%C3%B3pez');
  expect(rutaDeCaso('ASIGNADO_SIN_CUSTODIO', { id: 'a' })).toBeNull();
});

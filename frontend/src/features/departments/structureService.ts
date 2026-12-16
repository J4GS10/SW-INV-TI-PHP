import client from '../../api/axios';

export type StructureKind = 'departments' | 'positions';

/** A department or a position. `flag`: the department is active, or the position leads others. */
export interface StructureItem { id: number; name: string; costCenter: string | null; flag: boolean; row_version?: number }
interface Values { name: string; costCenter: string | null; flag: boolean }

interface DepartmentRow { DEP_Departamento: number; DEP_Nombre: string; DEP_Codigo_Costos: string | null; DEP_Activo: boolean; row_version?: number }
interface PositionRow { CAR_Cargo: number; CAR_Nombre: string; CAR_Es_Jefatura: boolean; row_version?: number }

const ROUTE: Record<StructureKind, string> = { departments: '/org/departamentos', positions: '/org/cargos' };

export const structureService = {
  list: async (kind: StructureKind): Promise<StructureItem[]> => {
    if (kind === 'departments') {
      return (await client.get<DepartmentRow[]>(ROUTE.departments)).data.map((d) => ({
        id: d.DEP_Departamento, name: d.DEP_Nombre, costCenter: d.DEP_Codigo_Costos, flag: d.DEP_Activo, row_version: d.row_version }));
    }
    return (await client.get<PositionRow[]>(ROUTE.positions)).data.map((c) => ({
      id: c.CAR_Cargo, name: c.CAR_Nombre, costCenter: null, flag: c.CAR_Es_Jefatura, row_version: c.row_version }));
  },
  /** A new department is always active: only an existing one can be turned off. */
  payload: (kind: StructureKind, values: Values, editing: boolean): Record<string, unknown> => (kind === 'departments'
    ? { DEP_Nombre: values.name, DEP_Codigo_Costos: values.costCenter, ...(editing ? { DEP_Activo: values.flag } : {}) }
    : { CAR_Nombre: values.name, CAR_Es_Jefatura: values.flag }),
  create: async (kind: StructureKind, data: Record<string, unknown>): Promise<void> => { await client.post(ROUTE[kind], data); },
  update: async (kind: StructureKind, id: number, data: Record<string, unknown>): Promise<void> => { await client.patch(`${ROUTE[kind]}/${id}`, data); },
  remove: async (kind: StructureKind, id: number): Promise<void> => { await client.delete(`${ROUTE[kind]}/${id}`); },
};

import client from '../../api/axios';
import type { PersonaResumen, WorkMode } from '../../types/users';
import type { NationalId } from '../../utils/nationalId';

export interface PersonaCreate {
  PER_Primer_Nombre: string;
  PER_Segundo_Nombre?: string;
  PER_Primer_Apellido: string;
  PER_Segundo_Apellido?: string;
  PER_Email_Corporativo: string;
  PER_Employee_Code?: string | null;
  /** Solo ADMIN_TI; null lo quita. */
  national_id?: NationalId | null;
  PER_Telefono_Pais?: string | null;
  PER_Telefono_Numero?: string | null;
  DEP_Departamento: number;
  CAR_Cargo: number;
  /** Jefe inmediato (opcional). */
  PER_Jefe?: string | null;
  /** Sede donde trabaja (alcance de datos). */
  SED_Sede?: number | null;
  PER_Modalidad?: WorkMode;
}

export interface PersonaUpdate {
  PER_Primer_Nombre?: string;
  PER_Segundo_Nombre?: string;
  PER_Primer_Apellido?: string;
  PER_Segundo_Apellido?: string;
  PER_Email_Corporativo?: string;
  PER_Employee_Code?: string | null;
  national_id?: NationalId | null;
  PER_Telefono_Pais?: string | null;
  PER_Telefono_Numero?: string | null;
  DEP_Departamento?: number;
  CAR_Cargo?: number;
  PER_Jefe?: string | null;
  SED_Sede?: number | null;
  PER_Modalidad?: WorkMode;
  PER_Estado?: boolean;
}

export interface ActivoVigente {
  MOV_Movimiento: string;
  MOV_Fecha_Asignacion: string;
  MOV_Observacion: string | null;
  activo?: { ACT_Codigo_Interno: string; ACT_Hostname: string | null };
  area?: { ARE_Nombre: string };
  tipo_movimiento?: { TMO_Nombre: string };
}

export interface OffboardingResult {
  status: string;
  persona_id: string;
  movimientos_cerrados: number;
  activos_devueltos_a_bodega: number;
  usuario_desactivado: boolean;
  persona_inactivada: boolean;
}

export const personService = {
  list: async (): Promise<PersonaResumen[]> => {
    const r = await client.get<PersonaResumen[]>('/org/personas');
    return r.data;
  },
  get: async (id: string): Promise<PersonaResumen> => {
    const r = await client.get<PersonaResumen>(`/org/personas/${id}`);
    return r.data;
  },
  create: async (data: PersonaCreate): Promise<PersonaResumen> => {
    const r = await client.post<PersonaResumen>('/org/personas', data);
    return r.data;
  },
  update: async (id: string, data: PersonaUpdate): Promise<PersonaResumen> => {
    const r = await client.patch<PersonaResumen>(`/org/personas/${id}`, data);
    return r.data;
  },
  /** Documento completo: cada consulta queda en la auditoría. */
  nationalId: async (id: string): Promise<NationalId | null> =>
    (await client.get<{ national_id: NationalId | null }>(`/org/personas/${id}/documento`)).data.national_id,
  delete: async (id: string): Promise<void> => {
    await client.delete(`/org/personas/${id}`);
  },
  asignacionesVigentes: async (id: string): Promise<ActivoVigente[]> => {
    const r = await client.get<ActivoVigente[]>(`/trazabilidad/persona/${id}/asignaciones`);
    return r.data;
  },
  offboarding: async (id: string, desactivarUsuario = true): Promise<OffboardingResult> => {
    const r = await client.post<OffboardingResult>(
      `/trazabilidad/persona/${id}/offboarding?desactivar_usuario=${desactivarUsuario}`,
    );
    return r.data;
  },
};

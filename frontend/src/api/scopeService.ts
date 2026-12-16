import client from './axios';
import type { SesionActiva } from '../types/users';

/** Sede visible para el usuario (todas si su alcance es global). */
export interface SedeAlcance {
  SED_Sede: number;
  SED_Nombre: string;
  /** "Municipio, País". */
  ubicacion?: string;
  /** País de la sede (ISO, «GT»): propone el código del teléfono. */
  pais_iso?: string | null;
  /** Moneda local de ese país; null si no tiene. */
  moneda?: string | null;
}

/** Un país ya registrado con una de sus regiones y ciudades (null si aún no tiene). */
export interface KnownPlace { iso: string; region: string | null; city: string | null }

export interface NewSite {
  country: string;
  country_name: string;
  currency: string | null;
  region: string;
  city: string;
  name: string;
  street: string | null;
}

/** Alcance de datos por sede y sesiones del propio usuario. */
export const scopeService = {
  getSedes: async (): Promise<SedeAlcance[]> => (await client.get<SedeAlcance[]>('/org/sedes')).data,
  getPlaces: async (): Promise<KnownPlace[]> => (await client.get<KnownPlace[]>('/org/lugares')).data,
  /** País, región y ciudad se crean con la sede si aún no existen. */
  createSite: async (site: NewSite): Promise<{ SED_Sede: number }> => (await client.post<{ SED_Sede: number }>('/org/sedes', site)).data,

  mySessions: async (): Promise<SesionActiva[]> => (await client.get<SesionActiva[]>('/me/sessions')).data,

  closeMySession: async (id: string): Promise<void> => {
    await client.delete(`/me/sessions/${id}`);
  },
};

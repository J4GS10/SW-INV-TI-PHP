import client from '../../api/axios';
import {
  UsuarioCreatePayload,
  UsuarioSistema,
  PersonaResumen,
  PersonaCombo,
  ResumenSeguridad,
  SesionActiva,
  UsuarioUpdatePayload,
} from '../../types/users';

/** Gestión de identidades y accesos (SUPER_ADMIN y ADMIN_SEGURIDAD). */
export const userService = {
  getUsuarios: async (): Promise<UsuarioSistema[]> => {
    const response = await client.get<UsuarioSistema[]>('/org/usuarios');
    return response.data;
  },

  getResumenSeguridad: async (): Promise<ResumenSeguridad> => {
    const response = await client.get<ResumenSeguridad>('/org/usuarios/seguridad/resumen');
    return response.data;
  },

  getAllPersonas: async (): Promise<PersonaCombo[]> => {
    const response = await client.get<PersonaCombo[]>('/org/personas');
    return response.data;
  },

  getPersonasSinUsuario: async (): Promise<PersonaResumen[]> => {
    const response = await client.get<PersonaResumen[]>('/org/personas/disponibles');
    return response.data;
  },

  /** Una contraseña fijada por el administrador es temporal: se cambia en el primer inicio de sesión. */
  createUser: async (data: UsuarioCreatePayload): Promise<void> => {
    await client.post('/org/usuarios', data);
  },

  updateUser: async (id: string, data: UsuarioUpdatePayload, confirmed = false): Promise<void> => {
    await client.patch(`/org/usuarios/${id}`, data, confirmed ? { params: { confirm: true } } : undefined);
  },

  setEstado: async (id: string, activo: boolean, confirmed = false): Promise<void> => {
    if (activo) {
      await client.patch(`/org/usuarios/${id}`, { USU_Estado: true });
    } else {
      await client.delete(`/org/usuarios/${id}`, confirmed ? { params: { confirm: true } } : undefined);
    }
  },

  /** Genera una contraseña temporal (se devuelve una sola vez) y cierra sus sesiones. */
  resetPassword: async (id: string): Promise<string> => {
    const response = await client.post<{ temporary_password: string }>(`/org/usuarios/${id}/password/reset`);
    return response.data.temporary_password;
  },

  /** Borra el código de operador (olvidado o expuesto); su dueño define uno nuevo en su perfil. */
  resetOperatorCode: async (id: string): Promise<void> => {
    await client.post(`/org/usuarios/${id}/operator-code/reset`);
  },

  reset2fa: async (id: string): Promise<void> => {
    await client.post(`/org/usuarios/${id}/2fa/reset`);
  },

  /** Temporary MFA exemption until the end of `until` (YYYY-MM-DD). */
  grantMfaExemption: async (id: string, until: string, reason: string): Promise<void> => {
    await client.put(`/org/usuarios/${id}/mfa-exemption`, { until, reason });
  },
  revokeMfaExemption: async (id: string): Promise<void> => {
    await client.delete(`/org/usuarios/${id}/mfa-exemption`);
  },

  /** Suspends the account with a reason, until the end of `until` (YYYY-MM-DD) or, with null, until it is unlocked. */
  lock: async (id: string, reason: string, until: string | null, confirmed = false): Promise<void> => {
    await client.post(`/org/usuarios/${id}/lock`, { reason, until }, { params: confirmed ? { confirm: true } : undefined });
  },

  /** Lifts both locks: the one from failed attempts and the one set by the administrator. */
  unlock: async (id: string): Promise<void> => {
    await client.post(`/org/usuarios/${id}/unlock`);
  },

  revokeSessions: async (id: string): Promise<void> => {
    await client.post(`/org/usuarios/${id}/sessions/revoke`);
  },

  /** Sesiones activas de todas las cuentas (dispositivo, IP, última actividad). */
  getActiveSessions: async (): Promise<SesionActiva[]> =>
    (await client.get<SesionActiva[]>('/org/usuarios/seguridad/sesiones')).data,

  /** Cierra una sesión concreta de otra cuenta. */
  closeSession: async (userId: string, sessionId: string): Promise<void> => {
    await client.delete(`/org/usuarios/${userId}/sessions/${sessionId}`);
  },
};

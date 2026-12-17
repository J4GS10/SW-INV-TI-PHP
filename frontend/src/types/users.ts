/** Dónde trabaja una persona dentro de su sede (una misma sede tiene gente en oficina y en casa). */
export const WORK_MODES = ['PRESENCIAL', 'TELETRABAJO', 'HIBRIDO'] as const;
export type WorkMode = typeof WORK_MODES[number];

import type { ExtraFunction, UserRole } from './auth';

// Interfaz completa de Persona (Tal como viene de /org/personas/disponibles)
export interface PersonaResumen {
  row_version?: number;
  PER_Persona: string;
  PER_Primer_Nombre: string;
  PER_Segundo_Nombre: string | null;
  PER_Primer_Apellido: string;
  PER_Segundo_Apellido: string | null;
  PER_Email_Corporativo: string;
  /** Código de país del teléfono (502), sin «+». */
  PER_Telefono_Pais?: string | null;
  /** Número nacional, solo dígitos. */
  PER_Telefono_Numero?: string | null;
  /** Teléfono completo E.164 (+50255551234), calculado por la base. */
  PER_Telefono_E164?: string | null;
  PER_Estado: boolean;
  /** Único dentro del país de su sede. */
  PER_Employee_Code?: string | null;
  PER_National_Id_Country?: string | null;
  /** Cifras visibles del documento de identidad; el completo se pide aparte. */
  PER_National_Id_Hint?: string | null;
  DEP_Departamento: number;
  CAR_Cargo: number;
  created_at: string; // Fecha ISO
  /** UUID de la persona jefe directo (sincronizado desde AD `manager`). */
  PER_Jefe?: string | null;
  /** Sede donde trabaja (alcance de datos). */
  SED_Sede?: number | null;
  /** Dónde trabaja dentro de su sede: oficina, casa o ambas. */
  PER_Modalidad?: WorkMode;
  /** objectGUID de AD; no nulo ⇒ la persona se sincroniza desde Active Directory. */
  PER_AD_GUID?: string | null;
  /** Fecha ISO de la última sincronización desde AD. */
  PER_AD_Sincronizado_En?: string | null;
  /** La persona con la que se unió este registro duplicado; su ficha es la que vale. */
  PER_Merged_Into?: string | null;
}

export interface PersonaCombo {
  PER_Persona: string;
  PER_Primer_Nombre: string;
  PER_Primer_Apellido: string;
  PER_Email_Corporativo: string;
  /** Inactiva = ya salió de la organización (no recibe equipos ni reporta tickets). */
  PER_Estado?: boolean;
}

export type PersonaBackend = PersonaResumen;

// Usuario del sistema con su estado de seguridad (tal como viene de /org/usuarios)
export interface UsuarioSistema {
  USU_Usuario: string;
  USU_Username: string;
  USU_Rol: UserRole;
  USU_Estado: boolean;
  USU_SSO_Habilitado: boolean;
  USU_SSO_Provider?: 'microsoft' | 'google' | null;
  USU_2FA_Habilitado?: boolean;
  USU_2FA_Metodo?: 'TOTP' | 'EMAIL' | null;
  /** Definió su código de operador (TI y técnicos). */
  codigo_operador_configurado?: boolean;
  USU_Ultimo_Login: string | null;
  /** Contraseña temporal asignada por un administrador: debe cambiarla al iniciar sesión. */
  USU_Debe_Cambiar_Password?: boolean;
  /** Fecha ISO hasta la que la cuenta está bloqueada por intentos fallidos. */
  USU_Bloqueado_Hasta?: string | null;
  /** Bloqueo puesto por el administrador del sistema (vigente): motivo y fin (null = hasta que lo quite). */
  bloqueo_admin_motivo?: string | null;
  bloqueo_admin_hasta?: string | null;
  USU_Intentos_Fallidos?: number;
  USU_Password_Cambiada_En?: string | null;
  /** El rol exige MFA y la cuenta no usa SSO. */
  mfa_requerido?: boolean;
  /** Excepción temporal del MFA vigente: hasta cuándo y por qué. */
  mfa_exento_hasta?: string | null;
  mfa_exento_motivo?: string | null;
  /** Alcance global otorgado (solo lo concede un SUPER_ADMIN). */
  USU_Alcance_Global?: boolean;
  /** Dirección de la foto de perfil en la API; null si la cuenta no tiene. */
  foto_url?: string | null;
  /** Ve todas las sedes: por rol de gobierno o por alcance global. */
  alcance_global_efectivo?: boolean;
  sedes?: { SED_Sede: number; SED_Nombre: string }[];
  /** Lo que el administrador del sistema le sumó a su rol. */
  functions?: ExtraFunction[];
  /** Correo de avisos propio de la cuenta, que puede repetirse; null = el del empleado. */
  notification_email?: string | null;
  /** Cuenta de administración que no es de ningún empleado (como la raíz). */
  without_employee?: boolean;
  persona: PersonaResumen; // Objeto anidado obligatorio
}

export interface PoliticaSeguridad {
  mfa_roles_obligatorios: string[];
  password_longitud_minima: number;
  password_mayuscula: boolean;
  password_minuscula: boolean;
  password_digito: boolean;
  password_simbolo: boolean;
  bloqueo_intentos: number;
  bloqueo_minutos: number;
  bloqueo_progresivo_tope_minutos?: number;
  sesion_inactividad_minutos: number;
  sesion_maxima_horas: number;
  password_historial?: number;
  password_bloquea_comunes?: boolean;
  aviso_dispositivo_nuevo?: boolean;
  cuentas_inactivas_dias?: number;
  auditoria_retencion_dias?: number;
}

export interface ResumenSeguridad {
  usuarios_activos: number;
  usuarios_inactivos: number;
  con_mfa: number;
  /** Porcentaje 0-100 de usuarios activos con MFA. */
  cobertura_mfa: number;
  mfa_pendiente_obligatorio: number;
  bloqueados: number;
  cambio_password_pendiente: number;
  sesiones_activas?: number;
  usuarios_alcance_global?: number;
  /** Cuentas de inventario sin sedes ni alcance global: no ven datos. */
  usuarios_sin_alcance?: number;
  /** Las políticas VPD de Oracle están activas (segunda capa del alcance). */
  rls_base_datos?: boolean;
  politica: PoliticaSeguridad;
}

/** Sesión de inicio (dispositivo) de una cuenta. */
export interface SesionActiva {
  id: string;
  usuario_id: string;
  creada_en: string | null;
  ultima_actividad: string | null;
  expira: string | null;
  ip: string | null;
  dispositivo: string | null;
  metodo: 'password' | '2fa' | 'sso';
  actual: boolean;
  username?: string;
  rol?: UserRole;
  nombre?: string;
  gestionable?: boolean;
}

export interface UsuarioCreatePayload {
  /** Missing in an administration account without an employee. */
  PER_Persona?: string;
  without_employee?: boolean;
  account_name?: string;
  notification_email?: string | null;
  USU_Username: string;
  USU_Password?: string;
  USU_Rol: UserRole;
  USU_SSO_Habilitado?: boolean;
  USU_SSO_Provider?: 'microsoft' | 'google' | null;
  USU_Alcance_Global?: boolean;
  sedes?: number[];
  functions?: ExtraFunction[];
}

export interface UsuarioUpdatePayload {
  /** Null or the employee's own: the messages go to the employee. */
  notification_email?: string | null;
  /** The e-mail of its person: password resets and single sign-on use it, so it is changed with the account. */
  PER_Email_Corporativo?: string;
  USU_Rol?: UserRole;
  USU_Estado?: boolean;
  USU_SSO_Habilitado?: boolean;
  USU_SSO_Provider?: 'microsoft' | 'google' | null;
  USU_Alcance_Global?: boolean;
  sedes?: number[];
  functions?: ExtraFunction[];
}

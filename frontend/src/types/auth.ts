export type UserRole = 'SUPER_ADMIN' | 'ADMIN_SEGURIDAD' | 'ADMIN_TI' | 'TECNICO' | 'AUDITOR' | 'CONSULTA'
  | 'COMPRAS' | 'ESCANER';

/**
 * Paso de seguridad pendiente. Mientras exista, el backend responde 403 con este
 * código en todo salvo el autoservicio (/me, /me/password, /me/2fa/*, logout).
 */
export type SessionRestriction = 'PASSWORD_CHANGE_REQUIRED' | 'MFA_ENROLLMENT_REQUIRED';

export const SESSION_RESTRICTIONS: readonly SessionRestriction[] = ['PASSWORD_CHANGE_REQUIRED', 'MFA_ENROLLMENT_REQUIRED'];

export const isSessionRestriction = (value: unknown): value is SessionRestriction =>
  typeof value === 'string' && (SESSION_RESTRICTIONS as readonly string[]).includes(value);

/** What the system administrator may add to the role of one account. Mirror of App\Dominio\ExtraFunction. */
export type ExtraFunction = 'VIEW_INVENTORY' | 'EXPORT_REPORTS' | 'REGISTER_EMPLOYEES' | 'REGISTER_ASSETS' | 'MANAGE_MODELS'
  | 'MANAGE_LOCATIONS' | 'MANAGE_CONSUMABLES' | 'APPROVE_REQUESTS';

export interface User {
  sub: string;
  role: UserRole;
  /** Only to show or hide: the server reads them from the database on every request. */
  functions?: ExtraFunction[];
  exp: number;
}

export interface AuthResponse {
  access_token: string;
  token_type: string;
  expires_in?: number;
  restriction?: SessionRestriction | null;
}

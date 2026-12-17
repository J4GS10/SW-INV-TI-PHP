import type { ExtraFunction, UserRole } from '../../types/auth';

export type AuthMethod = 'password' | 'sso';
export type SsoProvider = '' | 'microsoft' | 'google';

/** The account form (create and edit), shared by UserDialog and its sections. */
export interface UserFormValues {
  PER_Persona: string;
  USU_Username: string;
  /** Only when editing: the e-mail of its person. */
  PER_Email_Corporativo: string;
  /** Administration account that belongs to no employee: it has a name and a mailbox instead. */
  withoutEmployee: boolean;
  accountName: string;
  /** Own mailbox of the account; empty = the employee's. */
  notificationEmail: string;
  USU_Password: string;
  /** Empty until a person is chosen: it is prefilled with the suggested role. */
  USU_Rol: UserRole | '';
  authMethod: AuthMethod;
  USU_SSO_Habilitado: boolean;
  USU_SSO_Provider: SsoProvider;
  /** Data scope: every site (only a SUPER_ADMIN grants it)… */
  USU_Alcance_Global: boolean;
  /** …or the listed sites. */
  sedes: number[];
  /** Additional functions; those that do not fit the role are not sent. */
  functions: ExtraFunction[];
}

export const emptyUserForm: UserFormValues = {
  PER_Persona: '',
  USU_Username: '',
  PER_Email_Corporativo: '',
  withoutEmployee: false,
  accountName: '',
  notificationEmail: '',
  USU_Password: '',
  USU_Rol: '',
  authMethod: 'password',
  USU_SSO_Habilitado: false,
  USU_SSO_Provider: '',
  USU_Alcance_Global: false,
  sedes: [],
  functions: [],
};

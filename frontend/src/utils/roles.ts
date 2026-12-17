import type { ChipColor } from '../types/ui';
import type { ExtraFunction, User, UserRole } from '../types/auth';

/** Orden de presentación de los roles (de mayor a menor privilegio). */
export const ALL_ROLES: readonly UserRole[] = ['SUPER_ADMIN', 'ADMIN_SEGURIDAD', 'ADMIN_TI', 'TECNICO', 'AUDITOR', 'CONSULTA',
  'COMPRAS', 'ESCANER'];

/** Roles que administran identidades y accesos. */
export const IAM_ROLES: UserRole[] = ['SUPER_ADMIN', 'ADMIN_SEGURIDAD'];

// Espejo de los grupos de app/core/roles.py: el backend responde 403 a lo que
// el rol no ve; aquí solo se evita mostrar menús y acciones que fallarían.

/** Roles que ven el inventario (el administrador de seguridad no lo ve). Espejo de INVENTORY_READ_ROLES. */
export const INVENTORY_ROLES: UserRole[] = ['ADMIN_TI', 'TECNICO', 'AUDITOR', 'CONSULTA'];

/** Cualquier rol de la aplicación salvo el de identidades. Espejo de APP_ROLES. */
export const APP_ROLES: UserRole[] = [...INVENTORY_ROLES, 'COMPRAS'];

/** La pantalla del escáner: los roles del inventario y la cuenta de escáner (teléfono o tableta). */
export const SCANNER_ROLES: UserRole[] = [...INVENTORY_ROLES, 'ESCANER'];

/** Activos, consumibles y tablero. Espejo de STOCK_READ_ROLES. */
export const STOCK_ROLES: UserRole[] = INVENTORY_ROLES;

/** Software y licencias (páginas): administradores y auditor. */
export const SOFTWARE_PAGE_ROLES: UserRole[] = ['ADMIN_TI', 'AUDITOR'];

/** Compras: crean proveedores e ingresos a bodega. Espejo de PURCHASE_WRITE_ROLES. */
export const PURCHASE_WRITE_ROLES: UserRole[] = ['ADMIN_TI', 'COMPRAS'];

/** Compras en lectura. Espejo de PURCHASE_READ_ROLES. */
export const PURCHASE_READ_ROLES: UserRole[] = [...PURCHASE_WRITE_ROLES, 'AUDITOR'];

/** Ingresos a bodega: Compras registra; TI confirma y completa; los demás consultan. */
export const GOODS_RECEIPT_ROLES: UserRole[] = ['ADMIN_TI', 'TECNICO', 'AUDITOR', 'CONSULTA', 'COMPRAS'];

/** Garantías: datos de equipos concretos, fuera del alcance de Compras. */
export const WARRANTY_ROLES: UserRole[] = ['ADMIN_TI', 'AUDITOR'];

/** Exportes de valores (activos, consumibles, licencias). Espejo de FINANCE_EXPORT_ROLES. */
export const FINANCE_EXPORT_ROLES: UserRole[] = ['ADMIN_TI', 'AUDITOR', 'COMPRAS'];

/** Valor contable de los libros y categorías contables. Espejo de Roles::VALORACION. */
export const ACCOUNTING_ROLES: UserRole[] = FINANCE_EXPORT_ROLES;

/** Valor de un equipo concreto o de la estación de una persona. Espejo de Roles::VALORACION_DETALLE. */
export const ACCOUNTING_DETAIL_ROLES: UserRole[] = ['ADMIN_TI', 'AUDITOR'];

/** Definen las categorías contables (tasa y método). Espejo de Roles::CONFIGURACION_CONTABLE. */
export const ACCOUNTING_CONFIG_ROLES: UserRole[] = PURCHASE_WRITE_ROLES;

/** No ven costos ni montos (el servidor tampoco se los envía). Espejo de HIDE_COST_ROLES. */
export const HIDE_COST_ROLES: UserRole[] = ['TECNICO', 'CONSULTA', 'ESCANER'];

/** Operación diaria (altas, asignaciones, mantenimiento). Espejo de `require_operativo`. */
export const OPERATOR_ROLES: UserRole[] = ['ADMIN_TI', 'TECNICO'];

/** Administración del inventario (catálogos, compras, personas, bajas). Espejo de `require_admin`. */
export const INVENTORY_ADMIN_ROLES: UserRole[] = ['ADMIN_TI'];

/** Calidad de datos: cada quien ve lo que puede corregir (Compras, sus proveedores). Espejo de DataQualityController. */
export const DATA_QUALITY_ROLES: UserRole[] = ['ADMIN_TI', 'TECNICO', 'COMPRAS'];

/** Directorio y notificaciones: solo el administrador del sistema. */
export const DIRECTORY_ROLES: UserRole[] = ['SUPER_ADMIN'];

/** Aprueban bajas y sobrantes de otra persona. Espejo de `require_aprobador`. */
export const APPROVER_ROLES: UserRole[] = ['ADMIN_TI'];

/** Verifican la integridad del kardex (sello encadenado). */
export const KARDEX_VERIFIER_ROLES: UserRole[] = ['ADMIN_TI', 'AUDITOR'];

/** Personas y su información (fichas, asignaciones, instalaciones). Espejo de PEOPLE_READ_ROLES. */
export const INVENTORY_READER_ROLES: UserRole[] = ['ADMIN_TI', 'TECNICO', 'AUDITOR'];

/** Lectura de páginas administrativas del inventario (compras, personas): admins y auditor. */
export const ADMIN_READER_ROLES: UserRole[] = ['ADMIN_TI', 'AUDITOR'];

/** Bitácora de auditoría (el auditor la ve filtrada por su alcance). */
export const AUDIT_READER_ROLES: UserRole[] = ['SUPER_ADMIN', 'ADMIN_SEGURIDAD', 'AUDITOR'];

/** Roles con alcance global implícito; al resto se le asignan sedes. */
export const ALWAYS_GLOBAL_ROLES: readonly UserRole[] = ['SUPER_ADMIN', 'ADMIN_SEGURIDAD'];

/** Solo el administrador del sistema modifica cuentas (el backend también lo aplica). */
export function canManageRole(requester: UserRole | undefined): boolean {
  return requester === 'SUPER_ADMIN';
}

/** Roles que `requester` puede asignar a una cuenta. */
export function grantableRoles(requester: UserRole | undefined): UserRole[] {
  return canManageRole(requester) ? [...ALL_ROLES] : [];
}

/** Roles que pueden recibir algún aviso de umbral (los de gobierno y el escáner no). */
export const ALERT_RECEIVER_ROLES: UserRole[] = ['ADMIN_TI', 'TECNICO', 'COMPRAS', 'AUDITOR', 'CONSULTA'];

/** Additional functions and the roles that may receive each one. Mirror of App\Dominio\ExtraFunction::roles(). */
export const EXTRA_FUNCTIONS: Record<ExtraFunction, readonly UserRole[]> = {
  VIEW_INVENTORY: ['COMPRAS'],
  EXPORT_REPORTS: ['TECNICO', 'CONSULTA'],
  REGISTER_EMPLOYEES: ['TECNICO', 'CONSULTA', 'COMPRAS'],
  REGISTER_ASSETS: ['TECNICO'],
  MANAGE_MODELS: ['TECNICO', 'COMPRAS'],
  MANAGE_LOCATIONS: ['TECNICO'],
  MANAGE_CONSUMABLES: ['TECNICO'],
  APPROVE_REQUESTS: ['TECNICO', 'COMPRAS'],
};

/** The functions a role may receive, in the order of the list. */
export const functionsForRole = (role: UserRole | ''): ExtraFunction[] =>
  role === '' ? [] : (Object.keys(EXTRA_FUNCTIONS) as ExtraFunction[]).filter((f) => EXTRA_FUNCTIONS[f].includes(role));

/** Is the role one of those, or does the account have one of those functions? Same rule as the server (Usuario::alcanza). */
export const canReach = (user: Pick<User, 'role' | 'functions'> | null | undefined, roles: readonly UserRole[], functions: readonly ExtraFunction[] = []): boolean =>
  !!user && (roles.includes(user.role) || functions.some((f) => !!user.functions?.includes(f)));

/** Permisos de escritura de la cuenta: su rol más las funciones que le sumaron (la UI oculta lo que el backend rechazaría). */
export function permissionsFor(role: UserRole | undefined, functions: readonly ExtraFunction[] = []) {
  const has = (f: ExtraFunction) => functions.includes(f);
  return {
    canOperate: !!role && OPERATOR_ROLES.includes(role),
    /** Cuenta de escáner: una sola pantalla; sus cambios los autoriza un técnico con su código. */
    isScanner: role === 'ESCANER',
    /** Asignar, devolver, transferir y reportar una falla: TI y técnicos, o el escáner con el código de uno de ellos. */
    canOperateWithCode: !!role && (OPERATOR_ROLES.includes(role) || role === 'ESCANER'),
    canAdminInventory: !!role && INVENTORY_ADMIN_ROLES.includes(role),
    /** Alta de personas: TI, y quien crea cuentas (el empleado puede faltar al darle acceso). Espejo de POST /org/personas. */
    canCreatePeople: !!role && (INVENTORY_ADMIN_ROLES.includes(role) || IAM_ROLES.includes(role) || has('REGISTER_EMPLOYEES')),
    /** Registrar y corregir empleados en su lista (sin salidas, documento ni unir registros). */
    canRegisterPeople: !!role && (INVENTORY_ADMIN_ROLES.includes(role) || has('REGISTER_EMPLOYEES')),
    canRegisterAssets: !!role && (INVENTORY_ADMIN_ROLES.includes(role) || has('REGISTER_ASSETS')),
    canManageModels: !!role && (INVENTORY_ADMIN_ROLES.includes(role) || has('MANAGE_MODELS')),
    canManageLocations: !!role && (INVENTORY_ADMIN_ROLES.includes(role) || has('MANAGE_LOCATIONS')),
    canManageConsumables: !!role && (INVENTORY_ADMIN_ROLES.includes(role) || has('MANAGE_CONSUMABLES')),
    /** Reportes de control sin dinero ni datos de personas; los que sí los llevan, canExportControl. */
    canExport: !!role && (ADMIN_READER_ROLES.includes(role) || has('EXPORT_REPORTS')),
    canExportControl: !!role && ADMIN_READER_ROLES.includes(role),
    /** Listas de equipos y consumibles; el servidor quita los costos a quien no los ve. */
    canExportLists: !!role && (FINANCE_EXPORT_ROLES.includes(role) || has('EXPORT_REPORTS')),
    canExportFinance: !!role && FINANCE_EXPORT_ROLES.includes(role),
    canExportPurchases: !!role && (FINANCE_EXPORT_ROLES.includes(role) || role === 'COMPRAS'),
    canSeeInventory: !!role && (INVENTORY_ROLES.includes(role) || role === 'ESCANER' || has('VIEW_INVENTORY')),
    canSeePeople: !!role && (INVENTORY_READER_ROLES.includes(role) || role === 'ESCANER'),
    canSeeCosts: !!role && !HIDE_COST_ROLES.includes(role),
    canSeeSoftware: !!role && SOFTWARE_PAGE_ROLES.includes(role),
    canPurchase: !!role && PURCHASE_WRITE_ROLES.includes(role),
    /** Abrir la factura o foto de un ingreso (muestra precios); el técnico solo ve que existe. */
    canOpenPurchaseDocs: !!role && PURCHASE_READ_ROLES.includes(role),
    canApprove: !!role && (APPROVER_ROLES.includes(role) || has('APPROVE_REQUESTS')),
    canVerifyKardex: !!role && KARDEX_VERIFIER_ROLES.includes(role),
    /** Aprobaciones y demás lecturas de control (espejo de LECTURA_CONTROL del backend). */
    canReadControl: !!role && ADMIN_READER_ROLES.includes(role),
    /** Valor contable de un equipo y de la estación de trabajo de una persona. */
    canSeeAssetValue: !!role && ACCOUNTING_DETAIL_ROLES.includes(role),
    readOnly: role === 'AUDITOR' || role === 'CONSULTA',
    /** Campana y Mi cuenta → Notificaciones (espejo de AlertsController::RECEPTORES). */
    canReceiveAlerts: !!role && ALERT_RECEIVER_ROLES.includes(role),
    /** Mínimos y umbrales de aviso: TI todo; el técnico, lo de sus sedes. */
    canSetThresholds: !!role && OPERATOR_ROLES.includes(role),
  };
}

export function roleChipColor(role: UserRole): ChipColor {
  if (role === 'SUPER_ADMIN') return 'warning';
  if (role === 'ADMIN_SEGURIDAD') return 'secondary';
  if (role === 'ADMIN_TI') return 'primary';
  if (role === 'AUDITOR') return 'info';
  if (role === 'COMPRAS') return 'secondary';
  return 'default';
}

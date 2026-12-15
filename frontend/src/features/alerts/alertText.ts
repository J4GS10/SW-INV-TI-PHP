import type { TFunction } from 'i18next';

import type { UserRole } from '../../types/auth';
import { formatDate } from '../../utils/dates';
import {
  DATA_QUALITY_ROLES, FINANCE_EXPORT_ROLES, INVENTORY_ROLES, SOFTWARE_PAGE_ROLES, STOCK_ROLES, WARRANTY_ROLES,
} from '../../utils/roles';
import type { AlertNotification } from './alertService';
import { localeFor } from '../../utils/dates';

/**
 * Pantalla que abre el aviso para este rol (las mismas rutas y roles de App.tsx). Sin pantalla
 * para su rol, el aviso se lee en la campana y no lleva a ninguna parte.
 */
export function alertLink(kind: AlertNotification['kind'], role: UserRole | undefined): string | null {
  if (!role) return null;
  const can = (roles: readonly UserRole[]) => roles.includes(role);
  switch (kind) {
    case 'consumable_low':
    case 'ink_low':
      if (can(STOCK_ROLES)) return '/consumibles';
      return role === 'COMPRAS' ? '/compras/stock' : null;
    case 'license_seats':
    case 'license_expiring':
      return can(SOFTWARE_PAGE_ROLES) ? '/software' : null;
    case 'warranty_expiring':
      if (can(WARRANTY_ROLES)) return '/compras/garantias';
      return can(STOCK_ROLES) ? '/activos' : null;
    case 'loan_overdue':
      return can(INVENTORY_ROLES) ? '/operaciones/movimientos' : null;
    case 'ticket_stale':
      return can(INVENTORY_ROLES) ? '/mantenimiento' : null;
    case 'depreciation_ending':
      return can(FINANCE_EXPORT_ROLES) ? '/contabilidad/activos-fijos' : null;
    case 'model_end_of_support':
    case 'asset_too_old':
      return can(STOCK_ROLES) ? '/activos' : null;
    case 'data_quality':
      return can(DATA_QUALITY_ROLES) ? '/calidad-datos' : null;
    default:
      return null;
  }
}

type Params = AlertNotification['params'];

/** "2027-01" → "enero de 2027" en el idioma de la persona. */
export function formatMonth(value: unknown, language: string): string {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}$/.test(value)) return String(value ?? '');
  const [y, m] = value.split('-').map(Number);
  return new Intl.DateTimeFormat(localeFor(language), { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1));
}

/** Clave de traducción del título: algunas clases tienen variantes (vencida, completada, con sede). */
export function titleKey(kind: AlertNotification['kind'], params: Params): string {
  switch (kind) {
    case 'license_expiring': return params.expired ? 'license_expired' : 'license_expiring';
    case 'warranty_expiring': return params.site ? 'warranty_expiring_site' : 'warranty_expiring';
    case 'depreciation_ending': return params.done ? 'depreciation_done' : 'depreciation_ending';
    case 'model_end_of_support': return params.past ? 'model_end_of_support_past' : 'model_end_of_support';
    case 'digest': return 'digest';
    default: return kind;
  }
}

/** Título del aviso en el idioma de la persona, con fechas y meses legibles. */
export function alertTitle(n: Pick<AlertNotification, 'kind' | 'params' | 'title'>, t: TFunction, language: string): string {
  const p = n.params ?? {};
  const values: Record<string, unknown> = { ...p };
  for (const key of ['date', 'since', 'first'] as const) {
    if (typeof p[key] === 'string') values[key] = formatDate(p[key] as string, language);
  }
  if (p.month) values.month = formatMonth(p.month, language);
  return t(`alerts.title.${titleKey(n.kind, p)}`, { ...values, defaultValue: n.title });
}

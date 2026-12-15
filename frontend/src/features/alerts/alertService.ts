import client from '../../api/axios';
import type { MotivoRetiro, TipoCartucho } from '../../types/consumables';

/** Lo que el sistema vigila y avisa al cruzar su umbral (App\Alerts\Domain\AlertKind). */
export type AlertKind =
  | 'consumable_low' | 'ink_low' | 'license_seats' | 'license_expiring' | 'warranty_expiring'
  | 'loan_overdue' | 'ticket_stale' | 'depreciation_ending' | 'model_end_of_support' | 'asset_too_old';

export type NotificationKind = AlertKind | 'digest' | 'data_quality';

export interface AlertNotification {
  id: number;
  kind: NotificationKind;
  /** Texto en español (correo y registro); la pantalla lo traduce con `kind` y `params`. */
  title: string;
  params: Record<string, string | number | boolean | null | Record<string, number>>;
  link: string | null;
  created_at: string | null;
  read: boolean;
  /** Sigue bajo el umbral (no se resolvió todavía). */
  open: boolean;
}

export interface Inbox {
  unread: number;
  items: AlertNotification[];
}

export interface AlertPreference {
  kind: AlertKind;
  enabled: boolean;
  email: boolean;
  in_app: boolean;
  lead: number | null;
  /** La persona lo cambió; si no, rige el valor por defecto de su rol. */
  custom: boolean;
  role_default: boolean;
  lead_default: number | null;
  lead_max: number | null;
}

export interface AlertPreferenceChange {
  kind: AlertKind;
  enabled?: boolean;
  email?: boolean;
  in_app?: boolean;
  lead?: number | null;
  reset?: boolean;
}

export type ThresholdKeyName =
  | 'license_seats_percent' | 'license_expiring_days' | 'warranty_days' | 'loan_grace_days'
  | 'ticket_stale_days' | 'model_eos_days' | 'asset_max_age_years';

export interface ThresholdKeyInfo {
  key: ThresholdKeyName;
  default: number | null;
  min: number;
  max: number;
  by_site: boolean;
  subject: 'license' | 'asset_type' | null;
  subject_only: boolean;
  global_editable: boolean;
}

export interface ThresholdValue {
  key: ThresholdKeyName;
  site: number | null;
  subject: number | null;
  value: number;
  updated_at: string | null;
}

export interface ThresholdList {
  keys: ThresholdKeyInfo[];
  values: ThresholdValue[];
  /** Sedes del alcance; null = todas (alcance global). */
  sites: number[] | null;
  /** Nombres por id: sedes del alcance y, para TI, licencias y tipos de activo. */
  names: { sites: Record<string, string>; licenses?: Record<string, string>; asset_types?: Record<string, string> };
}

export interface CartridgeReading {
  kind: 'INSTALACION' | 'LECTURA' | 'RECARGA' | 'RETIRO';
  level: number;
  used: number;
  note: string | null;
  read_at: string | null;
  by: string | null;
}

export interface Cartridge {
  id: number;
  asset_id: string;
  asset_code: string;
  consumable_id: number;
  consumable: string;
  type: TipoCartucho;
  level: number;
  alert_level: number | null;
  site: number | null;
  installed_at: string | null;
  removed_at: string | null;
  removal_reason: MotivoRetiro | null;
  readings: CartridgeReading[];
  used_total: number;
}

export interface PrinterCartridges {
  compatible: { id: number; name: string; type: TipoCartucho | null; alert: number | null }[];
  cartridges: Cartridge[];
}

export const alertService = {
  inbox: async (): Promise<Inbox> => (await client.get<Inbox>('/me/notificaciones')).data,
  markRead: async (id: number): Promise<Inbox> => (await client.post<Inbox>(`/me/notificaciones/${id}/leida`)).data,
  markAllRead: async (): Promise<Inbox> => (await client.post<Inbox>('/me/notificaciones/leidas')).data,

  preferences: async (): Promise<AlertPreference[]> => (await client.get<AlertPreference[]>('/me/avisos')).data,
  savePreferences: async (items: AlertPreferenceChange[]): Promise<AlertPreference[]> =>
    (await client.put<AlertPreference[]>('/me/avisos', { items })).data,

  thresholds: async (): Promise<ThresholdList> => (await client.get<ThresholdList>('/avisos/umbrales')).data,
  /** `value: null` quita el valor y vuelve a regir el de arriba (sede → global → por defecto). */
  saveThreshold: async (data: { key: ThresholdKeyName; site?: number | null; subject?: number | null; value: number | null }): Promise<ThresholdList> =>
    (await client.put<ThresholdList>('/avisos/umbrales', data)).data,

  printer: async (assetId: string): Promise<PrinterCartridges> =>
    (await client.get<PrinterCartridges>(`/cartuchos/activo/${assetId}`)).data,
  reading: async (id: number, nivel: number, nota?: string): Promise<Cartridge> =>
    (await client.post<Cartridge>(`/cartuchos/${id}/lectura`, { nivel, nota })).data,
  refill: async (id: number, nivel: number, nota?: string): Promise<Cartridge> =>
    (await client.post<Cartridge>(`/cartuchos/${id}/recarga`, { nivel, nota })).data,
  remove: async (id: number, motivo: MotivoRetiro, nota?: string): Promise<Cartridge> =>
    (await client.post<Cartridge>(`/cartuchos/${id}/retiro`, { motivo, nota })).data,
};

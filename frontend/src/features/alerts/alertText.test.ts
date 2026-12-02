import { describe, expect, it } from 'vitest';
import type { TFunction } from 'i18next';

import { alertLink, alertTitle, formatMonth, titleKey } from './alertText';

const t = ((key: string, options: Record<string, unknown>) => `${key}|${JSON.stringify(options)}`) as unknown as TFunction;

describe('alertText', () => {
  it('elige la variante del título según los datos del aviso', () => {
    expect(titleKey('license_expiring', { expired: true })).toBe('license_expired');
    expect(titleKey('license_expiring', { expired: false })).toBe('license_expiring');
    expect(titleKey('warranty_expiring', { site: 'Central' })).toBe('warranty_expiring_site');
    expect(titleKey('warranty_expiring', { site: null })).toBe('warranty_expiring');
    expect(titleKey('depreciation_ending', { done: true })).toBe('depreciation_done');
    expect(titleKey('model_end_of_support', { past: true })).toBe('model_end_of_support_past');
    expect(titleKey('consumable_low', {})).toBe('consumable_low');
    expect(titleKey('digest', { count: 3 })).toBe('digest');
  });

  it('lleva a la pantalla que el rol puede abrir, o a ninguna', () => {
    expect(alertLink('consumable_low', 'TECNICO')).toBe('/consumibles');
    expect(alertLink('consumable_low', 'COMPRAS')).toBe('/compras/stock');
    expect(alertLink('warranty_expiring', 'ADMIN_TI')).toBe('/compras/garantias');
    expect(alertLink('warranty_expiring', 'TECNICO')).toBe('/activos');
    expect(alertLink('license_seats', 'TECNICO')).toBeNull();
    expect(alertLink('depreciation_ending', 'COMPRAS')).toBe('/contabilidad/activos-fijos');
    expect(alertLink('digest', 'ADMIN_TI')).toBeNull();
    expect(alertLink('ink_low', undefined)).toBeNull();
  });

  it('muestra el mes en el idioma de la persona', () => {
    expect(formatMonth('2027-01', 'es')).toMatch(/enero/);
    expect(formatMonth('2027-01', 'en')).toMatch(/January/);
    expect(formatMonth('no es mes', 'es')).toBe('no es mes');
  });

  it('traduce con los parámetros y deja el texto del servidor como respaldo', () => {
    const out = alertTitle({ kind: 'warranty_expiring', title: 'Garantías', params: { count: 2, month: '2027-03', site: null } }, t, 'es');
    expect(out).toContain('alerts.title.warranty_expiring|');
    expect(out).toContain('"count":2');
    expect(out).toContain('marzo');
    expect(out).toContain('"defaultValue":"Garantías"');
  });
});

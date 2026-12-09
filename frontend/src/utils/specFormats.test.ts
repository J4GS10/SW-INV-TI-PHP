import { describe, expect, it } from 'vitest';

import { HOSTNAME } from '../validation/schemas';
import { formatProblem, isPerUnit } from './specFormats';

describe('formatted specifications', () => {
  it('accepts IP, MAC and IMEI written in their usual ways', () => {
    expect(formatProblem('IP', '192.168.001.010')).toBeNull();
    expect(formatProblem('IP', '2001:db8::1')).toBeNull();
    expect(formatProblem('MAC', 'aa-bb-cc-dd-ee-0f')).toBeNull();
    expect(formatProblem('MAC', 'aabb.ccdd.ee0f')).toBeNull();
    expect(formatProblem('IMEI', '49 015420 323751 8')).toBeNull();
    expect(formatProblem('PHONE', '+502 5555-1234')).toBeNull();
  });

  it('warns about a malformed value while it is typed', () => {
    expect(formatProblem('IP', '192.168.1.256')).toBe('spec_ip');
    expect(formatProblem('MAC', 'AA:BB:CC')).toBe('spec_mac');
    expect(formatProblem('MAC', '00:00:00:00:00:00')).toBe('spec_mac');
    expect(formatProblem('IMEI', '490154203237519')).toBe('spec_imei');
    expect(formatProblem('PHONE', '5555')).toBe('spec_phone');
  });

  it('leaves alone empty values and types without a format', () => {
    expect(formatProblem('IP', '  ')).toBeNull();
    expect(formatProblem('TEXT', 'cualquier cosa')).toBeNull();
  });

  it('knows which data types belong to one unit', () => {
    expect(['IP', 'MAC', 'IMEI', 'PHONE'].every(isPerUnit)).toBe(true);
    expect(isPerUnit('NUMBER')).toBe(false);
    expect(isPerUnit(undefined)).toBe(false);
  });

  it('accepts only valid network names as hostname', () => {
    expect(HOSTNAME.test('pc-ventas01')).toBe(true);
    expect(HOSTNAME.test('SRV01.empresa.local')).toBe(true);
    for (const wrong of ['PC VENTAS', '-PC01', 'PC01-', 'PC_01', 'PC#1']) expect(HOSTNAME.test(wrong)).toBe(false);
  });
});

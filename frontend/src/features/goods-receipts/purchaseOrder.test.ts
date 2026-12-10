import { describe, expect, it } from 'vitest';
import { currenciesForSite, normalizePurchaseOrder, orderYearDiffers, purchaseOrderProblem } from './purchaseOrder';

describe('purchase order code', () => {
  it('accepts any spelling of the same code', () => {
    expect(normalizePurchaseOrder('oc gt 26-0007')).toBe('OCGT260007');
    expect(purchaseOrderProblem('oc gt 26-0007', true, 'GT')).toBeNull();
  });

  it('is required only when the origin demands it', () => {
    expect(purchaseOrderProblem(' ', true, 'GT')).toBe('order_required');
    expect(purchaseOrderProblem(' ', false, 'GT')).toBeNull();
  });

  it('rejects another format and another country', () => {
    expect(purchaseOrderProblem('OCGT267', true, 'GT')).toBe('order_invalid');
    expect(purchaseOrderProblem('OCPE260007', true, 'GT')).toBe('order_country');
    expect(purchaseOrderProblem('OCPE260007', true, null)).toBeNull();
  });

  it('warns about another year without rejecting it', () => {
    expect(orderYearDiffers('OCGT250900', '2026-01-04')).toBe(true);
    expect(orderYearDiffers('OCGT260007', '2026-01-04')).toBe(false);
    expect(orderYearDiffers('OCGT', '2026-01-04')).toBe(false);
  });
});

describe('currencies of a site', () => {
  const all = ['GTQ', 'USD', 'CHF', 'PEN'];
  it('offers the local one and the international ones', () => {
    expect(currenciesForSite(all, 'PEN')).toEqual(['USD', 'CHF', 'PEN']);
    expect(currenciesForSite(all, null)).toEqual(all);
  });
});

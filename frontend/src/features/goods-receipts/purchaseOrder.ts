/**
 * Purchase order code: OC + country of the site (ISO) + two-digit year + four digits, as in OCGT260007. The server
 * (PurchaseOrderCode) is the authority and stores the single spelling; this only warns while typing.
 */
export const normalizePurchaseOrder = (raw: string): string => raw.replace(/[\s._/-]/g, '').toUpperCase();

export type PurchaseOrderProblem = 'order_required' | 'order_invalid' | 'order_country';

export function purchaseOrderProblem(raw: string, required: boolean, country?: string | null): PurchaseOrderProblem | null {
  const code = normalizePurchaseOrder(raw);
  if (code === '') return required ? 'order_required' : null;
  const parts = /^OC([A-Z]{2})\d{6}$/.exec(code);
  if (!parts) return 'order_invalid';
  return country && parts[1] !== country ? 'order_country' : null;
}

/** An order of another year is accepted (December's arrives in January), but worth a second look. */
export function orderYearDiffers(raw: string, receivedDate: string): boolean {
  const parts = /^OC[A-Z]{2}(\d{2})\d{4}$/.exec(normalizePurchaseOrder(raw));
  return !!parts && receivedDate.length >= 4 && parts[1] !== receivedDate.slice(2, 4);
}

/** Local currency of the site's country plus the international ones; every currency when the country has none set. */
export function currenciesForSite(all: readonly string[], local?: string | null): string[] {
  return local ? all.filter((c) => c === local || c === 'USD' || c === 'CHF') : [...all];
}

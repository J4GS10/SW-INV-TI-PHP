/** Identity documents, with the same rules as the server (App\Dominio\NationalId). */
export interface NationalId { country: string; number: string }

export const normalizeNationalId = (raw: string): string => raw.replace(/[\s.-]/g, '').toUpperCase();

/** Guatemalan CUI: 8 digits, check digit (weighted sum, modulo 11), department (01-22) and municipality. */
const isCui = (n: string): boolean => {
  if (!/^\d{13}$/.test(n)) return false;
  const sum = [...n.slice(0, 8)].reduce((total, digit, i) => total + Number(digit) * (i + 2), 0);
  const department = Number(n.slice(9, 11));
  return sum % 11 === Number(n[8]) && department >= 1 && department <= 22 && Number(n.slice(11)) >= 1;
};

export const isNationalId = ({ country, number }: NationalId): boolean => {
  const clean = normalizeNationalId(number);
  if (country === 'GT') return isCui(clean);
  if (country === 'PE') return /^\d{8}$/.test(clean);
  return /^[A-Z]{2}$/.test(country) && /^[A-Z0-9]{5,20}$/.test(clean);
};

/** The name people use for the document in each country: DPI, DNI or a generic one. */
export const nationalIdName = (country?: string | null): 'GT' | 'PE' | 'other' => (country === 'GT' || country === 'PE' ? country : 'other');

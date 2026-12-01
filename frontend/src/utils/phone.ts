/**
 * Phone as two atomic parts: country calling code (502) and national number, digits only (55551234).
 * Same country table as the server (backend/api/src/Dominio/Telefono.php): change both together.
 */

export interface PhoneCountry {
  iso: string;
  code: string;
  min: number;
  max: number;
}

export const DEFAULT_PHONE_COUNTRY = '502';

export const PHONE_COUNTRIES: readonly PhoneCountry[] = [
  { iso: 'GT', code: '502', min: 8, max: 8 }, { iso: 'SV', code: '503', min: 8, max: 8 }, { iso: 'HN', code: '504', min: 8, max: 8 },
  { iso: 'NI', code: '505', min: 8, max: 8 }, { iso: 'CR', code: '506', min: 8, max: 8 }, { iso: 'PA', code: '507', min: 7, max: 8 },
  { iso: 'BZ', code: '501', min: 7, max: 7 }, { iso: 'MX', code: '52', min: 10, max: 10 }, { iso: 'US', code: '1', min: 10, max: 10 },
  { iso: 'CA', code: '1', min: 10, max: 10 }, { iso: 'DO', code: '1', min: 10, max: 10 }, { iso: 'PR', code: '1', min: 10, max: 10 },
  { iso: 'CU', code: '53', min: 8, max: 8 }, { iso: 'CO', code: '57', min: 10, max: 10 }, { iso: 'VE', code: '58', min: 10, max: 10 },
  { iso: 'EC', code: '593', min: 8, max: 9 }, { iso: 'PE', code: '51', min: 8, max: 9 }, { iso: 'BO', code: '591', min: 8, max: 8 },
  { iso: 'CL', code: '56', min: 9, max: 9 }, { iso: 'AR', code: '54', min: 10, max: 11 }, { iso: 'UY', code: '598', min: 8, max: 8 },
  { iso: 'PY', code: '595', min: 9, max: 9 }, { iso: 'BR', code: '55', min: 10, max: 11 }, { iso: 'ES', code: '34', min: 9, max: 9 },
  { iso: 'IT', code: '39', min: 6, max: 11 }, { iso: 'CH', code: '41', min: 9, max: 9 }, { iso: 'DE', code: '49', min: 6, max: 13 },
  { iso: 'FR', code: '33', min: 9, max: 9 }, { iso: 'GB', code: '44', min: 10, max: 10 }, { iso: 'PT', code: '351', min: 9, max: 9 },
  { iso: 'NL', code: '31', min: 9, max: 9 }, { iso: 'BE', code: '32', min: 8, max: 9 }, { iso: 'AT', code: '43', min: 7, max: 13 },
  { iso: 'IE', code: '353', min: 7, max: 9 }, { iso: 'CN', code: '86', min: 11, max: 11 }, { iso: 'JP', code: '81', min: 9, max: 10 },
  { iso: 'KR', code: '82', min: 9, max: 10 }, { iso: 'IN', code: '91', min: 10, max: 10 }, { iso: 'IL', code: '972', min: 8, max: 9 },
];

export const digitsOnly = (text: string): string => text.replace(/\D+/g, '');

/** First country with that calling code (several share +1). */
export const countryByCode = (code: string): PhoneCountry | undefined => PHONE_COUNTRIES.find((c) => c.code === code);

/** Calling code proposed for a site's country (ISO), or the company's default. */
export const codeForIso = (iso: string | null | undefined): string =>
  PHONE_COUNTRIES.find((c) => c.iso === (iso ?? '').toUpperCase())?.code ?? DEFAULT_PHONE_COUNTRY;

export type PhoneProblem = 'country' | 'length' | null;

/** Why the pair is not a phone, or null if it is (an empty number is valid: no phone). */
export const phoneProblem = (code: string, number: string): PhoneProblem => {
  const digits = digitsOnly(number);
  if (digits === '') return null;
  const country = countryByCode(code);
  if (!country) return 'country';
  return digits.length < country.min || digits.length > country.max ? 'length' : null;
};

/** «5555 1234»: groups of four, as people read it. */
export const formatNational = (digits: string): string => (digitsOnly(digits).match(/.{1,4}/g) ?? []).join(' ');

/** «+502 5555 1234» from a stored E.164 value (+50255551234); empty for none. */
export const formatE164 = (e164: string | null | undefined): string => {
  if (!e164) return '';
  const digits = digitsOnly(e164);
  for (const length of [3, 2, 1]) {
    const code = digits.slice(0, length);
    const rest = digits.slice(length);
    if (countryByCode(code) && phoneProblem(code, rest) === null) return `+${code} ${formatNational(rest)}`;
  }
  return e164;
};

/** Flag emoji from the ISO code (regional indicator letters). */
export const flagOf = (iso: string): string =>
  iso.toUpperCase().replace(/./g, (letter) => String.fromCodePoint(0x1f1a5 + letter.charCodeAt(0)));

/** Country name in the user's language. */
export const countryName = (iso: string, language: string): string => {
  try {
    return new Intl.DisplayNames([language], { type: 'region' }).of(iso) ?? iso;
  } catch {
    return iso;
  }
};

/** The most used calling code among existing records (e.g. suppliers), or the default. */
export const mostUsedCode = (codes: readonly (string | null | undefined)[]): string => {
  const counts = new Map<string, number>();
  for (const code of codes) if (code) counts.set(code, (counts.get(code) ?? 0) + 1);
  let best = DEFAULT_PHONE_COUNTRY;
  let max = 0;
  for (const [code, n] of counts) if (n > max) { best = code; max = n; }
  return best;
};

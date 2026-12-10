/**
 * Data types of a specification and the live check of the formatted ones (IMEI, phone) and of the IP and MAC
 * of a network interface. The server is the authority and stores the single spelling; this only warns while typing.
 */
export type SpecDataType = 'TEXT' | 'NUMBER' | 'LIST' | 'BOOLEAN' | 'CATALOG' | 'IMEI' | 'PHONE';
/** Also the addresses of a network interface (features/network), which are not specifications. */
export type FormattedType = SpecDataType | 'IP' | 'MAC';

/** What IT can choose when creating or editing a specification (a list is a text with allowed values). */
export const CONFIGURABLE_DATA_TYPES = ['TEXT', 'NUMBER', 'BOOLEAN', 'CATALOG', 'IMEI', 'PHONE'] as const;
export type ConfigurableDataType = (typeof CONFIGURABLE_DATA_TYPES)[number];

/** They identify one unit: never a factory value of a model, never repeated between assets in service. */
export const PER_UNIT_DATA_TYPES: readonly string[] = ['IMEI', 'PHONE'];
export const isPerUnit = (dataType: string | null | undefined): boolean => PER_UNIT_DATA_TYPES.includes(dataType ?? '');

/** An example of the expected format, shown as placeholder. */
export const FORMAT_EXAMPLES: Partial<Record<FormattedType, string>> = {
  IP: '192.168.1.20',
  MAC: 'AA:BB:CC:DD:EE:FF',
  IMEI: '490154203237518',
  PHONE: '+502 5555 1234',
};

const ipv4 = (v: string): boolean => {
  const parts = v.split('.');
  return parts.length === 4 && parts.every((p) => /^\d{1,3}$/.test(p) && Number(p) <= 255);
};
// IPv6 is checked loosely here (hex groups and colons); the server validates it fully.
const ipv6 = (v: string): boolean => v.includes(':') && /^[0-9a-f:.]+$/i.test(v) && (v.match(/::/g) ?? []).length <= 1;

const luhn = (digits: string): boolean => {
  let sum = 0;
  [...digits].reverse().forEach((d, i) => {
    const n = Number(d) * (i % 2 === 1 ? 2 : 1);
    sum += n > 9 ? n - 9 : n;
  });
  return sum % 10 === 0;
};

/** The reason a formatted value is wrong, or null when it is fine (or the type has no format). */
export const formatProblem = (dataType: string | null | undefined, raw: string): 'spec_ip' | 'spec_mac' | 'spec_imei' | 'spec_phone' | null => {
  const v = raw.trim();
  if (v === '') return null;
  switch (dataType) {
    case 'IP':
      return ipv4(v) || ipv6(v) ? null : 'spec_ip';
    case 'MAC': {
      const hex = v.replace(/[\s:.-]/g, '').toUpperCase();
      return /^[0-9A-F]{12}$/.test(hex) && hex !== '000000000000' && hex !== 'FFFFFFFFFFFF' ? null : 'spec_mac';
    }
    case 'IMEI': {
      const digits = v.replace(/[\s./-]/g, '');
      return /^\d{15}$/.test(digits) && luhn(digits) ? null : 'spec_imei';
    }
    case 'PHONE': {
      // A local number has 8 digits; with its country, up to 15 (E.164). The server checks it per country.
      const digits = v.replace(/\D/g, '');
      return /^[+\d\s().-]+$/.test(v) && digits.length >= 7 && digits.length <= 15 ? null : 'spec_phone';
    }
    default:
      return null;
  }
};

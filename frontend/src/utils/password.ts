/** Política de contraseñas (misma forma que `politica` del resumen de seguridad). */
export interface PasswordPolicy {
  minLength: number;
  upper: boolean;
  lower: boolean;
  digit: boolean;
  symbol: boolean;
  /** Earlier passwords, besides the current one, that cannot be repeated. */
  history?: number;
}

/** Valores por defecto del backend; se ajustan con la política real cuando se conoce. */
export const DEFAULT_PASSWORD_POLICY: PasswordPolicy = {
  minLength: 10,
  upper: true,
  lower: true,
  digit: true,
  symbol: false,
  history: 3,
};

export type PasswordRule =
  | 'min_length' | 'require_upper' | 'require_lower' | 'require_digit' | 'require_symbol'
  | 'no_repeated' | 'no_sequence' | 'no_username';

export interface PasswordRuleCheck {
  rule: PasswordRule;
  ok: boolean;
}

/** Same lists as the backend (`PoliticaContrasenas::SECUENCIAS`): 4 characters in a row are rejected. */
const SEQUENCES = [
  '0123456789', '9876543210', 'abcdefghijklmnopqrstuvwxyz', 'zyxwvutsrqponmlkjihgfedcba',
  'qwertyuiop', 'asdfghjkl', 'zxcvbnm', 'poiuytrewq', 'lkjhgfdsa', 'mnbvcxz',
];
const RUN = 4;

export const hasRepeatedRun = (password: string) => /(.)\1{3}/u.test(password);

export function hasSequence(password: string): boolean {
  const chars = Array.from(password.toLowerCase());
  for (let i = 0; i + RUN <= chars.length; i += 1) {
    const chunk = chars.slice(i, i + RUN).join('');
    if (SEQUENCES.some((sequence) => sequence.includes(chunk))) return true;
  }
  return false;
}

/**
 * Rules the backend always applies, shown before sending so nobody learns them from an error.
 * The username rule only applies when it is known (3 characters or more, as in the backend).
 */
export function checkPassword(password: string, policy: PasswordPolicy, username?: string): PasswordRuleCheck[] {
  const checks: PasswordRuleCheck[] = [{ rule: 'min_length', ok: password.length >= policy.minLength }];
  if (policy.upper) checks.push({ rule: 'require_upper', ok: /\p{Lu}/u.test(password) });
  if (policy.lower) checks.push({ rule: 'require_lower', ok: /\p{Ll}/u.test(password) });
  if (policy.digit) checks.push({ rule: 'require_digit', ok: /\d/.test(password) });
  if (policy.symbol) checks.push({ rule: 'require_symbol', ok: /[^\p{L}\p{N}]/u.test(password) });
  checks.push({ rule: 'no_repeated', ok: password.length > 0 && !hasRepeatedRun(password) });
  checks.push({ rule: 'no_sequence', ok: password.length > 0 && !hasSequence(password) });
  const user = username?.trim().toLowerCase() ?? '';
  if (user.length >= 3) checks.push({ rule: 'no_username', ok: password.length > 0 && !password.toLowerCase().includes(user) });
  return checks;
}

export const meetsPolicy = (password: string, policy: PasswordPolicy, username?: string) =>
  checkPassword(password, policy, username).every((check) => check.ok);

/**
 * Ajusta la política con el detalle de un error `PASSWORD_POLICY_VIOLATION:min_length:12,require_symbol`
 * (el backend informa las reglas incumplidas). Devuelve la política sin cambios si no aplica.
 */
export function policyFromViolation(detail: string | undefined, current: PasswordPolicy): PasswordPolicy {
  const reused = detail?.match(/^PASSWORD_REUSED:(\d+)$/);
  if (reused) return { ...current, history: Number(reused[1]) };
  if (!detail?.startsWith('PASSWORD_POLICY_VIOLATION:')) return current;
  const next = { ...current };
  for (const part of detail.slice('PASSWORD_POLICY_VIOLATION:'.length).split(',')) {
    const [rule, value] = part.split(':');
    if (rule === 'min_length' && Number(value) > 0) next.minLength = Number(value);
    if (rule === 'require_upper') next.upper = true;
    if (rule === 'require_lower') next.lower = true;
    if (rule === 'require_digit') next.digit = true;
    if (rule === 'require_symbol') next.symbol = true;
  }
  return next;
}

// Sin caracteres ambiguos (0/O, 1/l/I) para poder dictarla sin errores.
const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
const LOWER = 'abcdefghijkmnopqrstuvwxyz';
const DIGITS = '23456789';
const SYMBOLS = '#$%&*+-=?@';

/** Entero uniforme en [0, max) con CSPRNG (muestreo por rechazo, sin sesgo de módulo). */
function randomInt(max: number): number {
  const limit = Math.floor(0x1_0000_0000 / max) * max;
  const buffer = new Uint32Array(1);
  let value: number;
  do {
    crypto.getRandomValues(buffer);
    value = buffer[0];
  } while (value >= limit);
  return value % max;
}

const pick = (alphabet: string) => alphabet[randomInt(alphabet.length)];

/** Contraseña aleatoria fuerte: incluye mayúscula, minúscula, dígito y símbolo. */
export function generateStrongPassword(length = 16, policy: PasswordPolicy = DEFAULT_PASSWORD_POLICY): string {
  const size = Math.max(length, policy.minLength, 12);
  const all = UPPER + LOWER + DIGITS + SYMBOLS;
  // Se repite hasta cumplir también «sin 4 iguales» y «sin secuencias», como el backend.
  for (;;) {
    const chars = [pick(UPPER), pick(LOWER), pick(DIGITS), pick(SYMBOLS)];
    while (chars.length < size) chars.push(pick(all));
    // Fisher-Yates con el mismo generador.
    for (let i = chars.length - 1; i > 0; i -= 1) {
      const j = randomInt(i + 1);
      [chars[i], chars[j]] = [chars[j], chars[i]];
    }
    const candidate = chars.join('');
    if (!hasRepeatedRun(candidate) && !hasSequence(candidate)) return candidate;
  }
}

/** Política desde el resumen de seguridad del backend (`politica`). */
export const policyFromSummary = (politica: {
  password_historial?: number;
  password_longitud_minima: number;
  password_mayuscula: boolean;
  password_minuscula: boolean;
  password_digito: boolean;
  password_simbolo: boolean;
}): PasswordPolicy => ({
  history: politica.password_historial,
  minLength: politica.password_longitud_minima,
  upper: politica.password_mayuscula,
  lower: politica.password_minuscula,
  digit: politica.password_digito,
  symbol: politica.password_simbolo,
});

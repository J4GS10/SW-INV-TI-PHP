/**
 * Form drafts kept in the browser (localStorage), one per user and form.
 * Pure functions: the React side lives in hooks/useFormDraft.ts.
 *
 * Never stored: secrets (passwords, licence keys, operator codes, tokens, credentials) and files.
 */

export const DRAFT_PREFIX = 'borrador:';
export const DRAFT_TTL_MS = 7 * 24 * 60 * 60 * 1000;

export interface StoredDraft<T> {
  /** Form version the draft was written with. */
  v: number;
  /** When it was last saved (epoch ms). */
  at: number;
  data: T;
  /** `row_version` of the record being edited when it was saved: tells whether somebody else saved it since. */
  base?: number;
}

export type DraftLookup<T> =
  | { status: 'none' }
  | { status: 'found'; draft: StoredDraft<T> }
  /** There was a draft, but it expired or belongs to another version of the form: it has been removed. */
  | { status: 'outdated' };

const SECRET_KEY = /(pass(word)?|contrase|secret|token|credential|clave|license_?key|product_?key|operator_?code|codigo_?operador|totp|^otp$|^pin$|^code$)/i;

export const isSecretKey = (key: string): boolean => SECRET_KEY.test(key);

const isFileLike = (value: unknown): boolean =>
  (typeof File !== 'undefined' && value instanceof File) || (typeof Blob !== 'undefined' && value instanceof Blob);

/** Copy of the values without secrets, files or functions; `extraSecrets` adds field names specific to a form. */
export const stripSecrets = <T>(values: T, extraSecrets: readonly string[] = []): T => {
  const extra = new Set(extraSecrets);
  const clean = (value: unknown): unknown => {
    if (value === null || value === undefined) return value;
    if (isFileLike(value) || typeof value === 'function') return undefined;
    if (Array.isArray(value)) return value.map(clean).filter((v) => v !== undefined);
    if (value instanceof Date) return value.toISOString();
    if (typeof value === 'object') {
      const out: Record<string, unknown> = {};
      for (const [key, inner] of Object.entries(value as Record<string, unknown>)) {
        if (isSecretKey(key) || extra.has(key)) continue;
        const cleaned = clean(inner);
        if (cleaned !== undefined) out[key] = cleaned;
      }
      return out;
    }
    return value;
  };
  return clean(values) as T;
};

export const draftKey = (user: string, form: string, record?: string | number | null): string =>
  `${DRAFT_PREFIX}${user}:${form}${record === undefined || record === null || record === '' ? '' : `:${record}`}`;

const storage = (): Storage | null => {
  try {
    return typeof window !== 'undefined' ? window.localStorage : null;
  } catch {
    return null;
  }
};

export const saveDraft = <T>(key: string, version: number, data: T, now = Date.now(), base?: number): void => {
  const payload: StoredDraft<T> = { v: version, at: now, data, ...(base === undefined ? {} : { base }) };
  try {
    storage()?.setItem(key, JSON.stringify(payload));
  } catch { /* full or blocked storage: the form keeps working without drafts */ }
};

export const removeDraft = (key: string): void => {
  try {
    storage()?.removeItem(key);
  } catch { /* blocked storage */ }
};

export const loadDraft = <T>(key: string, version: number, now = Date.now()): DraftLookup<T> => {
  let raw: string | null = null;
  try {
    raw = storage()?.getItem(key) ?? null;
  } catch {
    return { status: 'none' };
  }
  if (raw === null) return { status: 'none' };
  try {
    const parsed = JSON.parse(raw) as Partial<StoredDraft<T>>;
    if (typeof parsed.at !== 'number' || parsed.v !== version || now - parsed.at > DRAFT_TTL_MS || parsed.data === undefined) {
      removeDraft(key);
      return { status: 'outdated' };
    }
    return { status: 'found', draft: parsed as StoredDraft<T> };
  } catch {
    removeDraft(key);
    return { status: 'outdated' };
  }
};

/** «You have a draft from N minutes ago», in the user's language. */
export const draftAge = (savedAt: number, language: string, justNow: string, now = Date.now()): string => {
  const seconds = Math.max(0, Math.round((now - savedAt) / 1000));
  if (seconds < 60) return justNow;
  const format = new Intl.RelativeTimeFormat(language, { numeric: 'auto' });
  const minutes = Math.round(seconds / 60);
  if (minutes < 60) return format.format(-minutes, 'minute');
  const hours = Math.round(minutes / 60);
  if (hours < 24) return format.format(-hours, 'hour');
  return format.format(-Math.round(hours / 24), 'day');
};

/** Removes every expired draft (of any user), so the browser does not keep old work forever. */
export const purgeExpiredDrafts = (now = Date.now()): void => {
  const store = storage();
  if (!store) return;
  try {
    const keys: string[] = [];
    for (let i = 0; i < store.length; i += 1) {
      const key = store.key(i);
      if (key?.startsWith(DRAFT_PREFIX)) keys.push(key);
    }
    for (const key of keys) {
      try {
        const parsed = JSON.parse(store.getItem(key) ?? '') as Partial<StoredDraft<unknown>>;
        if (typeof parsed.at !== 'number' || now - parsed.at > DRAFT_TTL_MS) store.removeItem(key);
      } catch {
        store.removeItem(key);
      }
    }
  } catch { /* blocked storage */ }
};

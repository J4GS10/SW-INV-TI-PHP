/**
 * Dates shown to people, always in the application's language (not the browser's) and in one format:
 *
 *   date        07 dic 2026
 *   date+time   07 dic 2026, 10:41 p. m.     (it: 07 dic 2026, 22:41 · en: Dec 07, 2026, 10:41 PM)
 *   time        10:41 p. m.
 *   relative    hace 5 minutos · ayer         (up to 7 days; then the date)
 *
 * Every screen formats through these helpers: no `toLocaleString()` without the app's language.
 */

const UNITS: [Intl.RelativeTimeFormatUnit, number][] = [
  ['minute', 60],
  ['hour', 60 * 60],
  ['day', 60 * 60 * 24],
];

const LOCALE_BY_LANGUAGE: Record<string, string> = { es: 'es-GT', en: 'en-US', it: 'it-IT' };

const DATE_OPTIONS: Intl.DateTimeFormatOptions = { day: '2-digit', month: 'short', year: 'numeric' };
const TIME_OPTIONS: Intl.DateTimeFormatOptions = { hour: '2-digit', minute: '2-digit' };

/** The application's language ("es", "en-US"…) as the locale used for every date. */
export function localeFor(language: string | undefined): string {
  const code = (language ?? 'es').split('-')[0].toLowerCase();
  return LOCALE_BY_LANGUAGE[code] ?? 'es-GT';
}

/** Parses the backend's ISO dates; those without a zone are UTC (as the system stores them). */
export function parseApiDate(value: string | null | undefined): Date | null {
  if (!value) return null;
  const hasZone = /[zZ]|[+-]\d{2}:?\d{2}$/.test(value);
  const date = new Date(hasZone ? value : `${value}Z`);
  return Number.isNaN(date.getTime()) ? null : date;
}

type DateInput = string | number | Date | null | undefined;

/**
 * Any date the screens handle, as a Date: "YYYY-MM-DD" (a calendar day: noon, so no time zone moves
 * it to another day), a backend date-time, epoch milliseconds or a Date.
 */
function toDate(value: DateInput): Date | null {
  if (value === null || value === undefined || value === '') return null;
  if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : value;
  if (typeof value === 'number') return new Date(value);
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return new Date(`${value}T12:00:00`);
  return parseApiDate(value);
}

/** 07 dic 2026. Unreadable input is shown as it came; nothing, as a dash. */
export function formatDate(value: DateInput, language?: string): string {
  const date = toDate(value);
  if (!date) return value ? String(value) : '—';
  return date.toLocaleDateString(localeFor(language), DATE_OPTIONS);
}

/** 07 dic 2026, 10:41 p. m., in the local time. */
export function formatDateTimeValue(value: DateInput, language?: string): string {
  const date = toDate(value);
  if (!date) return value ? String(value) : '—';
  return date.toLocaleString(localeFor(language), { ...DATE_OPTIONS, ...TIME_OPTIONS });
}

/** 10:41 p. m. */
export function formatTime(value: DateInput, language?: string): string {
  const date = toDate(value);
  if (!date) return value ? String(value) : '—';
  return date.toLocaleTimeString(localeFor(language), TIME_OPTIONS);
}

/** Same as formatDateTimeValue, for callers that already hold a Date. */
export const formatDateTime = (date: Date, language: string) => formatDateTimeValue(date, language);

/** Only the time when it is today; otherwise date and time. */
export function formatTimeOrDateTime(date: Date, language: string, now = new Date()): string {
  return date.toDateString() === now.toDateString() ? formatTime(date, language) : formatDateTimeValue(date, language);
}

/** "hace 5 minutos", "ayer"… up to 7 days; after that, the date. */
export function formatRelativeDate(date: Date, language: string, now = new Date()): string {
  const seconds = Math.round((date.getTime() - now.getTime()) / 1000);
  const abs = Math.abs(seconds);
  if (abs < 7 * 24 * 60 * 60) {
    const rtf = new Intl.RelativeTimeFormat(localeFor(language), { numeric: 'auto' });
    if (abs < 60) return rtf.format(0, 'minute');
    let unit: Intl.RelativeTimeFormatUnit = 'minute';
    let size = 60;
    for (const [candidate, candidateSize] of UNITS) {
      if (abs >= candidateSize) {
        unit = candidate;
        size = candidateSize;
      }
    }
    return rtf.format(Math.round(seconds / size), unit);
  }
  return formatDate(date, language);
}

/** Month name ("diciembre") in the application's language; `month` is 1-12. */
export function monthName(month: number, language?: string): string {
  return new Date(2000, month - 1, 1).toLocaleDateString(localeFor(language), { month: 'long' });
}

/** A date's calendar day in local time (YYYY-MM-DD); `toISOString()` gives UTC's. */
export function fechaLocal(d: Date): string {
  const mm = String(d.getMonth() + 1).padStart(2, '0');
  const dd = String(d.getDate()).padStart(2, '0');
  return `${d.getFullYear()}-${mm}-${dd}`;
}

/** Today's date in local time (YYYY-MM-DD). `toISOString()` gives UTC's: after 18:00 in Guatemala it would be tomorrow. */
export function hoyLocal(desplazamientoDias = 0): string {
  const d = new Date();
  d.setDate(d.getDate() + desplazamientoDias);
  return fechaLocal(d);
}

/**
 * A calendar day (YYYY-MM-DD) chosen in a filter, as the instant it starts or ends in the user's local
 * time, with its zone: the API stores UTC, and a date-time without a zone would be read as UTC.
 */
export function localDayStartIso(day: string): string {
  return new Date(`${day}T00:00:00`).toISOString();
}

export function localDayEndIso(day: string): string {
  return new Date(`${day}T23:59:59.999`).toISOString();
}

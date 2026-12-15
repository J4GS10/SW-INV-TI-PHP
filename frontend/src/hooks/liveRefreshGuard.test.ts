import { expect, test } from 'vitest';

// Every source file, as text: the rule below is about how screens are written.
const sources = import.meta.glob<string>(['../**/*.ts', '../**/*.tsx', '!../**/*.test.*'], { query: '?raw', import: 'default', eager: true });

/**
 * A screen that reloads on live changes starts a new request while an older one may still be running
 * (a filter changed, another change arrived). If the older answer came last it replaced newer data on
 * screen: another date, another site, another person. useLatestRequest discards it; this test keeps
 * a new screen from forgetting it.
 */
test('every loader that reloads on live changes discards late answers with useLatestRequest', () => {
  const missing = Object.entries(sources)
    .filter(([path, code]) => !path.endsWith('/useLiveRefresh.ts') && /\buseLiveRefresh\(/.test(code) && !/\buseLatestRequest\(/.test(code))
    .map(([path]) => path);
  expect(missing).toEqual([]);
});

/**
 * A write whose answer replaces what the loader shows must also call latest(): a load still running when
 * the person saved (they had just picked the site) answered later and put back the state from before.
 * Seen in the month-end close: the month showed as open again although it was closed.
 */
test('a write never sets directly, from await, the state its guarded loader also sets', () => {
  const offending = Object.entries(sources).flatMap(([path, code]) => {
    if (!/\buseLatestRequest\(/.test(code)) return [];
    // Setters the loader calls only while its answer is the latest: `if (isLatest()) setX(…)` or after `if (!isLatest()) return;`.
    const guarded = new Set([
      ...[...code.matchAll(/if \(isLatest\(\)\)\s*(set[A-Z]\w*)\(/g)].map((m) => m[1]),
      ...[...code.matchAll(/if \(!isLatest\(\)\) return;(?:\s*\/\/[^\n]*)*\s*(set[A-Z]\w*)\(/g)].map((m) => m[1]),
    ]);
    return [...code.matchAll(/\b(set[A-Z]\w*)\(await /g)].filter((m) => guarded.has(m[1])).map((m) => `${path}: ${m[1]}`);
  });
  expect(offending).toEqual([]);
});

test('the rule sees the screens (the file list is not empty)', () => {
  expect(Object.keys(sources).filter((p) => p.includes('/features/')).length).toBeGreaterThan(50);
});

/**
 * `new Date().toISOString()` gives the UTC day: after 18:00 in Guatemala it is already tomorrow, and the server
 * rejects a purchase date «in the future». Today's date and dates shown as days come from utils/dates (hoyLocal,
 * fechaLocal).
 */
test('no form takes a calendar day from toISOString (it is the UTC day, not the local one)', () => {
  const offending = Object.entries(sources)
    .filter(([path, code]) => !path.endsWith('/utils/dates.ts') && /toISOString\(\)\.(?:slice\(0, 10\)|split\('T'\)\[0\]|substring\(0, 10\))/.test(code))
    .map(([path]) => path);
  expect(offending).toEqual([]);
});

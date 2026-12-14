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

test('the rule sees the screens (the file list is not empty)', () => {
  expect(Object.keys(sources).filter((p) => p.includes('/features/')).length).toBeGreaterThan(50);
});

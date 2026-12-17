import { expect, it } from 'vitest';
import es from './es.json';

const sources = import.meta.glob<string>(['../**/*.{ts,tsx}', '!../**/*.test.*'], { query: '?raw', import: 'default', eager: true });

/** A text removed from the dictionaries while a screen still uses it would show its key to the user. */
it('every text named in the code exists', () => {
  const known = new Set<string>();
  const walk = (node: object, path: string) => Object.entries(node).forEach(([key, value]) => {
    known.add(path + key.replace(/_(one|other|many)$/, ''));
    known.add(path + key);
    if (typeof value === 'object') walk(value as object, `${path}${key}.`);
  });
  walk(es, '');
  const missing = Object.entries(sources).flatMap(([file, code]) =>
    [...code.matchAll(/\bt\(\s*'([a-z_0-9]+(?:\.[A-Za-z_0-9]+)+)'/g)].map((m) => m[1]).filter((key) => !known.has(key)).map((key) => `${file}: ${key}`));
  expect(missing).toEqual([]);
});

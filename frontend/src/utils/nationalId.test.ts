import { expect, test } from 'vitest';
import { isNationalId, nationalIdName } from './nationalId';

test.each([
  ['GT', '1234 56789 0101', true],
  ['GT', '1234567880101', false],
  ['GT', '1234567892301', false],
  ['PE', '12345678', true],
  ['PE', '1234567A', false],
  ['CH', 'ab-123.45', true],
  ['CH', 'A1', false],
])('%s %s → %s', (country, number, valid) => expect(isNationalId({ country, number })).toBe(valid));

test('each country calls its document by its own name', () => {
  expect([nationalIdName('GT'), nationalIdName('PE'), nationalIdName('CH'), nationalIdName(null)]).toEqual(['GT', 'PE', 'other', 'other']);
});

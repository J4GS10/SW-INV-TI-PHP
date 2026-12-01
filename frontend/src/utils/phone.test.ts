import { expect, test } from 'vitest';

import { codeForIso, countryName, digitsOnly, flagOf, formatE164, formatNational, mostUsedCode, phoneProblem } from './phone';

test('only digits are kept', () => {
  expect(digitsOnly('+502 5555-1234')).toBe('50255551234');
});

test('the length depends on the country', () => {
  expect(phoneProblem('502', '5555 1234')).toBeNull();
  expect(phoneProblem('502', '5555123')).toBe('length');
  expect(phoneProblem('1', '2125551234')).toBeNull();
  expect(phoneProblem('1', '55551234')).toBe('length');
  expect(phoneProblem('507', '2123456')).toBeNull();
  expect(phoneProblem('999', '55551234')).toBe('country');
  expect(phoneProblem('502', '')).toBeNull();
});

test('readable forms', () => {
  expect(formatNational('55551234')).toBe('5555 1234');
  expect(formatE164('+50255551234')).toBe('+502 5555 1234');
  expect(formatE164('+12125551234')).toBe('+1 2125 5512 34');
  expect(formatE164(null)).toBe('');
});

test('the site country proposes its calling code', () => {
  expect(codeForIso('GT')).toBe('502');
  expect(codeForIso('mx')).toBe('52');
  expect(codeForIso(null)).toBe('502');
  expect(codeForIso('ZZ')).toBe('502');
});

test('flag, name and the most used code', () => {
  expect(flagOf('GT')).toBe('🇬🇹');
  expect(countryName('GT', 'es')).toBe('Guatemala');
  expect(mostUsedCode(['52', '502', '52', null])).toBe('52');
  expect(mostUsedCode([])).toBe('502');
});

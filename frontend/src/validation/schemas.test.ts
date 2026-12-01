import { expect, test } from 'vitest';

import { assetSchema, consumableSchema, email, integer, issueText, money, pastDate, personSchema, providerSchema, text } from './schemas';

const errorsOf = (result: { success: boolean; error?: { issues: { path: PropertyKey[]; message: string }[] } }) =>
  Object.fromEntries((result.error?.issues ?? []).map((i) => [i.path.join('.'), i.message]));

test('text: trimmed, with limits and pattern; only spaces is empty', () => {
  const rule = text({ min: 2, max: 5, required: true, pattern: /^[a-z]+$/ });
  expect(rule.safeParse('abc').success).toBe(true);
  expect(errorsOf(rule.safeParse('   '))['']).toBe('validation.required');
  expect(errorsOf(rule.safeParse('a'))['']).toBe('validation.min_length|{"n":2}');
  expect(errorsOf(rule.safeParse('abcdef'))['']).toBe('validation.max_length|{"n":5}');
  expect(errorsOf(rule.safeParse('ab1'))['']).toBe('validation.characters');
  expect(text({ max: 5 }).safeParse(null).success).toBe(true);
});

test('money, integers and dates follow the server', () => {
  expect(money().safeParse('1250.50').success).toBe(true);
  expect(errorsOf(money().safeParse('-1'))['']).toBe('validation.non_negative');
  expect(errorsOf(money().safeParse('1.234'))['']).toBe('validation.money');
  expect(errorsOf(money().safeParse('1234567890123'))['']).toBe('validation.money');
  expect(integer({ min: 0 }).safeParse('0').success).toBe(true);
  expect(errorsOf(integer({ min: 1 }).safeParse('0'))['']).toBe('validation.min_value|{"n":1}');
  expect(errorsOf(integer({ min: 0 }).safeParse('2.5'))['']).toBe('validation.integer');
  expect(errorsOf(pastDate(true).safeParse('2999-01-01'))['']).toBe('validation.not_future');
  expect(pastDate(true).safeParse('2026-01-01').success).toBe(true);
  expect(errorsOf(email(true).safeParse('ana@'))['']).toBe('validation.email');
});

test('person: names with accents are valid; digits and a bad phone are not', () => {
  const base = { PER_Primer_Nombre: 'José', PER_Primer_Apellido: 'Núñez-O’Brien', PER_Email_Corporativo: 'jose@x.gt', DEP_Departamento: 1, CAR_Cargo: 2, SED_Sede: 3 };
  expect(personSchema(true).safeParse(base).success).toBe(true);
  const wrong = errorsOf(personSchema(true).safeParse({ ...base, PER_Primer_Nombre: 'J0sé', SED_Sede: '', PER_Telefono_Pais: '502', PER_Telefono_Numero: '5555' }));
  expect(wrong.PER_Primer_Nombre).toBe('validation.name_characters');
  expect(wrong.SED_Sede).toBe('validation.required');
  expect(wrong.PER_Telefono_Numero).toBe('validation.phone');
  expect(personSchema(false).safeParse({ ...base, SED_Sede: '' }).success).toBe(true);
});

test('provider, asset and consumable limits', () => {
  expect(errorsOf(providerSchema.safeParse({ PRV_Nombre: 'x'.repeat(151) })).PRV_Nombre).toBe('validation.max_length|{"n":150}');
  const asset = { ACT_Serie_Fabricante: 'SN-123', ACT_Fecha_Compra: '2026-01-01', TAC_Tipo_Activo: 1, MOD_Modelo: 2, EOP_Estado_Operativo: 3 };
  expect(assetSchema.safeParse(asset).success).toBe(true);
  expect(errorsOf(assetSchema.safeParse({ ...asset, ACT_Costo: '-5', ACT_Serie_Fabricante: '  ' }))).toMatchObject({
    ACT_Costo: 'validation.non_negative', ACT_Serie_Fabricante: 'validation.required' });
  expect(errorsOf(consumableSchema.safeParse({ CON_Nombre: 'Tóner', CON_Stock_Minimo: -1 })).CON_Stock_Minimo).toBe('validation.min_value|{"n":0}');
});

test('messages are translated with their values', () => {
  const t = ((key: string, values?: Record<string, number>) => `${key}:${values?.n ?? ''}`) as never;
  expect(issueText(t, 'validation.max_length|{"n":50}')).toBe('validation.max_length:50');
  expect(issueText(t, undefined)).toBeUndefined();
});

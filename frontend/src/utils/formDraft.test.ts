import { afterEach, expect, test } from 'vitest';

import { DRAFT_TTL_MS, draftKey, isSecretKey, loadDraft, purgeExpiredDrafts, removeDraft, saveDraft, stripSecrets } from './formDraft';

afterEach(() => window.localStorage.clear());

test('the key separates user, form and record', () => {
  expect(draftKey('ana', 'asset')).toBe('borrador:ana:asset');
  expect(draftKey('ana', 'asset', 42)).toBe('borrador:ana:asset:42');
  expect(draftKey('luis', 'asset', 42)).not.toBe(draftKey('ana', 'asset', 42));
  expect(draftKey('ana', 'asset', null)).toBe('borrador:ana:asset');
});

test('saves and loads a draft of the same version', () => {
  const key = draftKey('ana', 'provider');
  saveDraft(key, 1, { name: 'Intelaf' }, 1000);
  expect(loadDraft(key, 1, 2000)).toEqual({ status: 'found', draft: { v: 1, at: 1000, data: { name: 'Intelaf' } } });
});

test('a draft of another form version is dropped and reported', () => {
  const key = draftKey('ana', 'provider');
  saveDraft(key, 1, { name: 'Intelaf' });
  expect(loadDraft(key, 2)).toEqual({ status: 'outdated' });
  expect(window.localStorage.getItem(key)).toBeNull();
});

test('a draft older than 7 days expires', () => {
  const key = draftKey('ana', 'provider');
  saveDraft(key, 1, { name: 'x' }, 0);
  expect(loadDraft(key, 1, DRAFT_TTL_MS).status).toBe('found');
  expect(loadDraft(key, 1, DRAFT_TTL_MS + 1)).toEqual({ status: 'outdated' });
});

test('corrupt content is removed instead of breaking the form', () => {
  window.localStorage.setItem('borrador:ana:asset', '{not json');
  expect(loadDraft('borrador:ana:asset', 1)).toEqual({ status: 'outdated' });
  expect(window.localStorage.getItem('borrador:ana:asset')).toBeNull();
});

test('nothing found when there is no draft, and remove is harmless', () => {
  expect(loadDraft('borrador:ana:none', 1)).toEqual({ status: 'none' });
  removeDraft('borrador:ana:none');
});

test('secrets and files never reach the draft', () => {
  const file = new File(['x'], 'factura.pdf');
  const clean = stripSecrets({
    name: 'Ana', password: 'p', current_password: 'p', USU_Contrasena: 'p', LIC_Clave: 'K-1', license_key: 'K',
    operator_code: '135790', code: '135790', token: 't', totp: '123456', attachment: file,
    lines: [{ item: 'Laptop', secret: 's' }, file], custom: 'drop me', when: new Date('2026-11-27T10:00:00Z'),
  }, ['custom']);
  expect(clean).toEqual({ name: 'Ana', lines: [{ item: 'Laptop' }], when: '2026-11-27T10:00:00.000Z' });
});

test('ordinary field names are not mistaken for secrets', () => {
  for (const key of ['PER_Nombre', 'ACT_Serie_Fabricante', 'document_number', 'notes', 'PRV_Telefono', 'ACT_Hostname', 'barcode_text']) {
    expect(isSecretKey(key)).toBe(false);
  }
});

test('purging removes only expired drafts', () => {
  saveDraft('borrador:ana:a', 1, {}, 0);
  saveDraft('borrador:ana:b', 1, {}, DRAFT_TTL_MS);
  window.localStorage.setItem('app-sidebar-collapsed', 'true');
  purgeExpiredDrafts(DRAFT_TTL_MS + 10);
  expect(window.localStorage.getItem('borrador:ana:a')).toBeNull();
  expect(window.localStorage.getItem('borrador:ana:b')).not.toBeNull();
  expect(window.localStorage.getItem('app-sidebar-collapsed')).toBe('true');
});

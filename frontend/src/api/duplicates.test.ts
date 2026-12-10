import { afterEach, expect, test, vi } from 'vitest';
import { AxiosHeaders, type AxiosError, type AxiosInstance } from 'axios';
import { onDuplicateFound, resolveDuplicate } from './duplicates';

const client = { request: vi.fn(), patch: vi.fn(), get: vi.fn() };
const api = client as unknown as AxiosInstance;
const original = { url: '/compras/proveedores', method: 'post', data: '{"PRV_Nombre":"Kingstom"}', headers: new AxiosHeaders({ 'Idempotency-Key': 'vieja' }) };
const failure = (detail: string, duplicate?: object) => ({ response: { status: 409, data: { detail, duplicate } } }) as unknown as AxiosError;
const matches = [{ name: 'Kingston', active: true }];
let remove = () => undefined as void;

afterEach(() => { remove(); vi.clearAllMocks(); });

test('a similar name is sent again, confirmed and as a new request', async () => {
  const ask = vi.fn().mockResolvedValue(true);
  remove = onDuplicateFound(ask);
  client.request.mockResolvedValue({ status: 201 });
  expect(await resolveDuplicate(api, original, failure('SIMILAR_NAME_EXISTS', { name: 'Kingstom', matches, reactivate: null }))).toEqual({ status: 201 });
  expect(ask).toHaveBeenCalledWith({ kind: 'similar', name: 'Kingstom', matches });
  const sent = client.request.mock.calls[0][0];
  expect([sent.data, sent.headers['X-Confirm-Similar'], sent.headers['Idempotency-Key']]).toEqual([original.data, '1', undefined]);
});

test('a deactivated record comes back reactivated, with the shape the form expects', async () => {
  remove = onDuplicateFound(() => Promise.resolve(true));
  client.patch.mockResolvedValue({ data: 'catálogo' });
  client.get.mockResolvedValue({ data: 'marca' });
  const reactivate = { url: '/catalogos/marcas/5', data: { activo: true }, record: '/cat/marcas/5' };
  expect(await resolveDuplicate(api, original, failure('INACTIVE_DUPLICATE', { name: 'HP', matches, reactivate }))).toEqual({ data: 'marca' });
  expect(client.patch).toHaveBeenCalledWith('/catalogos/marcas/5', { activo: true });
  expect(await resolveDuplicate(api, original, failure('INACTIVE_DUPLICATE', { name: 'HP', matches, reactivate: { ...reactivate, record: null } }))).toEqual({ data: 'catálogo' });
});

test('cancelling, or any other conflict, leaves the error to the form', async () => {
  remove = onDuplicateFound(() => Promise.resolve(false));
  expect(await resolveDuplicate(api, original, failure('SIMILAR_NAME_EXISTS', { name: 'Kingstom', matches, reactivate: null }))).toBeNull();
  expect(await resolveDuplicate(api, original, failure('BRAND_ALREADY_EXISTS'))).toBeNull();
  expect(client.request).not.toHaveBeenCalled();
});

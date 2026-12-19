import { AxiosError, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import { expect, test } from 'vitest';
import client from './axios';
import { getApiErrorDetail } from './errors';

/** A download (an acta, a PDF) that the server refuses: its JSON comes back wrapped in a Blob. */
const refusedDownload = (body: Blob, contentType: string) => {
  const config = { method: 'post', url: '/trazabilidad/acta/lote', responseType: 'blob', headers: {} } as unknown as InternalAxiosRequestConfig;
  return (async () => {
    throw new AxiosError('Request failed with status code 400', 'ERR_BAD_REQUEST', config, undefined,
      { status: 400, data: body, headers: { 'content-type': contentType }, config, statusText: '' } as AxiosResponse);
  }) as unknown as InternalAxiosRequestConfig['adapter'];
};

test('the reason of a refused download reaches the screen instead of a generic error', async () => {
  const body = new Blob([JSON.stringify({ detail: 'CANNOT_MIX_DIFFERENT_PEOPLE_IN_SAME_DOCUMENT' })], { type: 'application/json' });
  const error = await client.post('/trazabilidad/acta/lote', {}, { responseType: 'blob', adapter: refusedDownload(body, 'application/json') }).catch((e: unknown) => e);
  expect(getApiErrorDetail(error)).toBe('CANNOT_MIX_DIFFERENT_PEOPLE_IN_SAME_DOCUMENT');
});

test('a body that is not JSON is left as it came', async () => {
  const body = new Blob(['<html>proxy</html>'], { type: 'text/html' });
  const error = await client.post('/x', {}, { responseType: 'blob', adapter: refusedDownload(body, 'text/html') }).catch((e: unknown) => e);
  expect(getApiErrorDetail(error)).toBeUndefined();
  expect((error as AxiosError).response?.data).toBeInstanceOf(Blob);
});

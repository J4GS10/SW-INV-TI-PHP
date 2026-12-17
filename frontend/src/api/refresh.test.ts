import axios, { AxiosError, type AxiosResponse } from 'axios';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import { refreshAccessToken, RefreshUnavailableError } from './refresh';

const answer = (status: number) => new AxiosError('x', undefined, undefined, undefined, { status } as AxiosResponse);

beforeEach(() => { vi.useFakeTimers(); });
afterEach(() => { vi.useRealTimers(); vi.restoreAllMocks(); });

test('only a rejection of the server means the session is over', async () => {
  const post = vi.spyOn(axios, 'post').mockRejectedValue(answer(401));
  await expect(refreshAccessToken()).resolves.toBeNull();
  expect(post).toHaveBeenCalledTimes(1);
});

test('a cut connection is retried and, when the signal is back, the session goes on', async () => {
  vi.spyOn(axios, 'post').mockRejectedValueOnce(new AxiosError('Network Error')).mockResolvedValueOnce({ data: { access_token: 'nuevo' } });
  const result = refreshAccessToken();
  await vi.runAllTimersAsync();
  await expect(result).resolves.toBe('nuevo');
});

test.each([undefined, 429, 503])('without an answer about the session (%s) it does not say it is over', async (status) => {
  vi.spyOn(axios, 'post').mockRejectedValue(status ? answer(status) : new AxiosError('Network Error'));
  const result = expect(refreshAccessToken()).rejects.toBeInstanceOf(RefreshUnavailableError);
  await vi.runAllTimersAsync();
  await result;
});

test('when the server says what to sign it asks again at once, and only once', async () => {
  const told = new AxiosError('x', undefined, undefined, undefined,
    { status: 401, data: { detail: 'USE_DPOP_NONCE' }, headers: { 'dpop-nonce': 'abc' } } as unknown as AxiosResponse);
  const post = vi.spyOn(axios, 'post').mockRejectedValueOnce(told).mockResolvedValueOnce({ data: { access_token: 'nuevo' } });
  await expect(refreshAccessToken()).resolves.toBe('nuevo');
  expect(post).toHaveBeenCalledTimes(2);
  expect(window.localStorage.getItem('iti-session-nonce')).toBeNull(); // the last answer brought none

  post.mockReset().mockRejectedValue(told);
  await expect(refreshAccessToken()).resolves.toBeNull();
  expect(post).toHaveBeenCalledTimes(2);
});

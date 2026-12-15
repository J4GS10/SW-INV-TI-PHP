import { act, render, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, expect, test, vi } from 'vitest';

import { authSync } from '../api/authSync';
import { refreshAccessToken, RefreshUnavailableError } from '../api/refresh';
import { tokenStorage } from '../api/tokenStorage';
import { AuthProvider } from './AuthContext';
import { useAuth, type AuthContextType } from './auth-context';

vi.mock('../api/authSync', () => ({
  authSync: { askPeersForSession: vi.fn(), announceLogout: vi.fn(), subscribe: vi.fn(() => () => undefined) },
}));
vi.mock('../api/refresh', async (original) => ({ ...(await original<typeof import('../api/refresh')>()), refreshAccessToken: vi.fn() }));
vi.mock('../api/liveUpdates', () => ({ liveUpdates: { start: vi.fn(), stop: vi.fn(), subscribe: vi.fn(() => () => undefined) } }));
vi.mock('../features/auth/authService', () => ({ authService: { logout: vi.fn(), logoutAll: vi.fn(), me: vi.fn(() => Promise.resolve()) } }));

/** Unsigned token: the client only decodes it (the server checks the signature). */
const token = (sub: string): string => {
  const part = (o: object) => btoa(JSON.stringify(o)).replace(/=+$/, '').replace(/\+/g, '-').replace(/\//g, '_');
  return `${part({ alg: 'HS256', typ: 'JWT' })}.${part({ sub, role: 'CONSULTA', exp: Math.floor(Date.now() / 1000) + 900 })}.firma`;
};

/** A promise the test settles when it wants, to fix the order of events. */
function deferred<T>(): { promise: Promise<T>; resolve: (v: T) => void } {
  let resolve!: (v: T) => void;
  const promise = new Promise<T>((r) => { resolve = r; });
  return { promise, resolve };
}

let auth: AuthContextType;
const Probe = ({ onAuth }: { onAuth: (value: AuthContextType) => void }) => { onAuth(useAuth()); return null; };
const keep = (value: AuthContextType) => { auth = value; };
const mount = () => render(<AuthProvider><Probe onAuth={keep} /></AuthProvider>);

beforeEach(() => {
  vi.clearAllMocks();
  tokenStorage.clear();
});
afterEach(() => tokenStorage.clear());

test('a sign-in while the other tabs are being asked is not undone by the late "no session"', async () => {
  const peers = deferred<boolean>();
  vi.mocked(authSync.askPeersForSession).mockReturnValue(peers.promise);
  mount();
  await waitFor(() => expect(authSync.askPeersForSession).toHaveBeenCalled()); // the check on load is under way

  const fresh = token('person-1');
  act(() => auth.login(fresh));
  expect(auth.isAuthenticated).toBe(true);

  await act(async () => peers.resolve(false));
  await waitFor(() => expect(auth.isLoading).toBe(false));
  expect(auth.isAuthenticated).toBe(true);
  expect(auth.user?.sub).toBe('person-1');
  expect(tokenStorage.getAccessToken()).toBe(fresh);
});

test('a refresh that ends after a sign-in does not bring back the previous session token', async () => {
  tokenStorage.startSession(); // reload with the tab's session marker: it refreshes with the cookie
  const renewal = deferred<string | null>();
  const stale = token('previous-person');
  vi.mocked(refreshAccessToken).mockImplementation(() => renewal.promise.then((t) => { tokenStorage.setAccessToken(t); return t; }));
  mount();
  await waitFor(() => expect(refreshAccessToken).toHaveBeenCalled()); // the refresh on load is under way

  const fresh = token('person-1');
  act(() => auth.login(fresh));
  await act(async () => renewal.resolve(stale));
  await waitFor(() => expect(auth.isLoading).toBe(false));
  expect(auth.user?.sub).toBe('person-1');
  expect(tokenStorage.getAccessToken()).toBe(fresh);
});

test('a slow refresh does not reopen a session signed out meanwhile', async () => {
  vi.mocked(authSync.askPeersForSession).mockResolvedValue(false);
  mount();
  await waitFor(() => expect(auth.isLoading).toBe(false));
  act(() => auth.login(token('person-1')));

  const renewal = deferred<string | null>();
  const renewed = token('person-1');
  vi.mocked(refreshAccessToken).mockImplementation(() => renewal.promise.then((t) => { tokenStorage.setAccessToken(t); return t; }));
  let result: Promise<boolean> | undefined;
  act(() => { result = auth.renewSession(); });
  act(() => auth.logout());

  await act(async () => renewal.resolve(renewed));
  expect(await result).toBe(false);
  expect(auth.isAuthenticated).toBe(false);
  expect(tokenStorage.getAccessToken()).toBeNull();
});

test('without explicit changes in between, the check on load applies as before', async () => {
  vi.mocked(authSync.askPeersForSession).mockResolvedValue(false);
  mount();
  await waitFor(() => expect(auth.isLoading).toBe(false));
  expect(auth.isAuthenticated).toBe(false);
});

test('a refresh cut by the network or a reload keeps the tab session, so the next load recovers it', async () => {
  tokenStorage.startSession();
  vi.mocked(refreshAccessToken).mockRejectedValue(new RefreshUnavailableError());
  mount();
  await waitFor(() => expect(auth.isLoading).toBe(false));
  expect(tokenStorage.hasActiveSession()).toBe(true);
});

test('a renewal without signal does not sign the person out', async () => {
  vi.mocked(authSync.askPeersForSession).mockResolvedValue(false);
  mount();
  await waitFor(() => expect(auth.isLoading).toBe(false));
  act(() => auth.login(token('person-1')));
  vi.mocked(refreshAccessToken).mockRejectedValue(new RefreshUnavailableError());
  await act(async () => { expect(await auth.renewSession()).toBe(false); });
  expect(auth.isAuthenticated).toBe(true);
});

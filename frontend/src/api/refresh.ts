import axios from 'axios';

import { NONCE_HEADER, proofHeader, rememberNonce } from './sessionKey';
import { tokenStorage } from './tokenStorage';

const baseURL = import.meta.env.VITE_API_URL ?? '/api/v1';

let inFlight: Promise<string | null> | null = null;

/** The server could not be asked (no signal, the page reloading, a restart): nothing is known about the session. */
export class RefreshUnavailableError extends Error {
  constructor() {
    super('REFRESH_UNAVAILABLE');
    this.name = 'RefreshUnavailableError';
  }
}

const ATTEMPTS = 3;
const RETRY_MS = 700;
/** Only these answers say the session is over; a cut connection, a 429 or a 5xx do not. */
const REJECTED = new Set([400, 401, 403, 422]);

async function doRefresh(): Promise<string | null> {
  const path = `${baseURL}/login/refresh`;
  let told = false;
  for (let attempt = 1; ; attempt++) {
    try {
      const resp = await axios.post(
        path,
        {},
        { headers: { 'Content-Type': 'application/json', ...(await proofHeader('POST', path)) }, timeout: 15_000, withCredentials: true },
      );
      rememberNonce(resp.headers?.[NONCE_HEADER]);
      const token = resp.data?.access_token as string | undefined;
      if (token) {
        tokenStorage.setAccessToken(token);
        return token;
      }
      return null;
    } catch (error: unknown) {
      const status = axios.isAxiosError(error) ? error.response?.status : undefined;
      // The server says what to sign (the page was reloaded, or another tab renewed): sign that and ask again, once.
      const detail = axios.isAxiosError(error) ? (error.response?.data as { detail?: unknown } | undefined)?.detail : undefined;
      if (status === 401 && detail === 'USE_DPOP_NONCE' && !told) {
        told = true;
        rememberNonce(axios.isAxiosError(error) ? error.response?.headers?.[NONCE_HEADER] : null);
        attempt--;
        continue;
      }
      if (status !== undefined && REJECTED.has(status)) return null;
      if (attempt >= ATTEMPTS) throw new RefreshUnavailableError();
      await new Promise((resolve) => setTimeout(resolve, RETRY_MS * attempt));
    }
  }
}

/**
 * Refresca el access token usando la cookie HttpOnly del refresh token.
 *
 * El backend ROTA el refresh token en cada uso y trata el reuso como robo, así
 * que dos refresh simultáneos con la misma cookie no deben ocurrir:
 * - dentro de la pestaña, una sola promesa en vuelo;
 * - entre pestañas, un Web Lock (`navigator.locks`) los serializa: la segunda
 *   pestaña espera y refresca después con la cookie ya rotada.
 *
 * `null`: el servidor dijo que la sesión terminó. Si no se le pudo preguntar, lanza RefreshUnavailableError
 * y la sesión no se toca.
 */
export function refreshAccessToken(): Promise<string | null> {
  inFlight ??= (async () => {
    const locks = typeof navigator !== 'undefined' ? navigator.locks : undefined;
    if (locks?.request) {
      return locks.request('iti-auth-refresh', doRefresh);
    }
    return doRefresh();
  })().finally(() => {
    inFlight = null;
  });
  return inFlight;
}

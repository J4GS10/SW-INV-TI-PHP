/**
 * The key that ties a session to this browser (DPoP, RFC 9449).
 *
 * The browser creates it once and keeps it in IndexedDB as non-extractable: it can sign with it, but nobody, not even
 * this code, can read it. Signing in registers it and every renewal of the session is signed with it, so a refresh
 * cookie copied to another computer cannot renew anything.
 *
 * One key serves every session of the browser: a failed sign-in in one tab must not replace the key another is using.
 */
const DATABASE = 'iti-session';
const STORE = 'keys';
const KEY_ID = 'browser';
const ALGORITHM = { name: 'ECDSA', namedCurve: 'P-256' };

export const PROOF_HEADER = 'DPoP';
export const NONCE_HEADER = 'dpop-nonce';

const encoder = new TextEncoder();
const base64Url = (bytes: Uint8Array): string =>
  btoa(Array.from(bytes, (b) => String.fromCharCode(b)).join('')).replace(/\+/g, '-').replace(/\//g, '_').replace(/=/g, '');
const part = (value: unknown): string => base64Url(encoder.encode(JSON.stringify(value)));

const result = <T>(request: IDBRequest<T>): Promise<T> => new Promise((resolve, reject) => {
  request.onsuccess = () => resolve(request.result);
  request.onerror = () => reject(request.error ?? new Error('IndexedDB'));
});

async function openDatabase(): Promise<IDBDatabase> {
  const request = indexedDB.open(DATABASE, 1);
  request.onupgradeneeded = () => { request.result.createObjectStore(STORE); };
  return result(request);
}

async function loadKey(): Promise<CryptoKeyPair> {
  const database = await openDatabase();
  try {
    const read = () => result<CryptoKeyPair | undefined>(database.transaction(STORE).objectStore(STORE).get(KEY_ID));
    const saved = await read();
    if (saved) return saved;
    const created = await crypto.subtle.generateKey(ALGORITHM, false, ['sign', 'verify']);
    // Two tabs at once: `add` keeps the first one and both read it back.
    await result(database.transaction(STORE, 'readwrite').objectStore(STORE).add(created, KEY_ID)).catch(() => undefined);
    const kept = await read();
    if (!kept) throw new Error('KEY_NOT_KEPT');
    return kept;
  } finally {
    database.close();
  }
}

/**
 * What to sign in the next renewal, as the last answer of the server said. It is not a secret (without the key it is
 * worth nothing) and it is shared by the tabs and kept across reloads: without it every page load would begin with a
 * refused renewal, only to be told what to sign.
 */
const NONCE_KEY = 'iti-session-nonce';
export const rememberNonce = (nonce: unknown): void => {
  try {
    if (typeof nonce === 'string' && nonce !== '') window.localStorage.setItem(NONCE_KEY, nonce);
    else window.localStorage.removeItem(NONCE_KEY);
  } catch { /* storage blocked: the server repeats it */ }
};
const savedNonce = (): string | null => {
  try { return window.localStorage.getItem(NONCE_KEY); } catch { return null; }
};

/**
 * The signed proof for a request, or null in a browser that cannot keep keys (very old, or with storage blocked): the
 * session then works as before, without being tied to it.
 */
export async function sessionProof(method: string, path: string): Promise<string | null> {
  try {
    const { privateKey, publicKey } = await loadKey();
    const nonce = savedNonce();
    const { kty, crv, x, y } = await crypto.subtle.exportKey('jwk', publicKey);
    const signed = `${part({ typ: 'dpop+jwt', alg: 'ES256', jwk: { kty, crv, x, y } })}.${part({
      htm: method,
      htu: new URL(path, window.location.origin).href,
      iat: Math.floor(Date.now() / 1000),
      jti: base64Url(crypto.getRandomValues(new Uint8Array(16))),
      ...(nonce === null ? {} : { nonce }),
    })}`;
    const signature = await crypto.subtle.sign({ name: 'ECDSA', hash: 'SHA-256' }, privateKey, encoder.encode(signed));
    return `${signed}.${base64Url(new Uint8Array(signature))}`;
  } catch {
    return null;
  }
}

/** The header to add to a request that opens or renews a session. */
export async function proofHeader(method: string, path: string): Promise<Record<string, string>> {
  const proof = await sessionProof(method, path);
  return proof === null ? {} : { [PROOF_HEADER]: proof };
}

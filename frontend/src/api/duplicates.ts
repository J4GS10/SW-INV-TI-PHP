import type { AxiosError, AxiosInstance, AxiosRequestConfig, AxiosResponse } from 'axios';

/** What the server found before creating a record (App\Http\DuplicateGuardListener). */
export interface DuplicateFound {
  kind: 'inactive' | 'similar';
  name: string;
  matches: { name: string; active: boolean }[];
}

interface DuplicateBody {
  detail?: unknown;
  duplicate?: Omit<DuplicateFound, 'kind'> & { reactivate: { url: string; data: Record<string, boolean>; record: string | null } | null };
}

type Ask = (found: DuplicateFound) => Promise<boolean>;
let ask: Ask | null = null;

/** The dialog that asks (components/DuplicateDialog); returns how to remove it. */
export const onDuplicateFound = (handler: Ask) => {
  ask = handler;
  return () => { if (ask === handler) ask = null; };
};

/**
 * Asks the person and finishes the creation for the form that started it, which only sees its record:
 * a deactivated one comes back reactivated; a similar one is sent again, confirmed. null = nothing
 * to resolve or the person cancelled: the form gets the error.
 */
export async function resolveDuplicate(client: AxiosInstance, original: AxiosRequestConfig, error: AxiosError): Promise<AxiosResponse | null> {
  const body = error.response?.data as DuplicateBody | undefined;
  const found = body?.duplicate;
  if (!ask || !found) return null;
  const { name, matches, reactivate } = found;
  if (body.detail === 'SIMILAR_NAME_EXISTS') {
    if (!await ask({ kind: 'similar', name, matches })) return null;
    // Es otra petición: lleva su propia clave de idempotencia.
    const headers = { ...original.headers, 'X-Confirm-Similar': '1', 'Idempotency-Key': undefined };
    return client.request({ ...original, headers });
  }
  if (body.detail !== 'INACTIVE_DUPLICATE' || !reactivate || !await ask({ kind: 'inactive', name, matches })) return null;
  const response = await client.patch(reactivate.url, reactivate.data);
  return reactivate.record ? client.get(reactivate.record) : response;
}

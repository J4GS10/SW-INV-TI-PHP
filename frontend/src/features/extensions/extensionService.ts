import client from '../../api/axios';

export interface ExtensionInput {
  number: string;
  area_id: number | null;
  position: string | null;
  asset_id: string | null;
  notes: string | null;
}

/** A phone extension: of an area or a position, not of the phone that answers it. */
export interface Extension extends ExtensionInput {
  id: number;
  site_id: number;
  site: string;
  area: string | null;
  asset_code: string | null;
  active: boolean;
  row_version: number;
}

export interface ExtensionEvent {
  id: number;
  type: 'CREATED' | 'CHANGED' | 'DEVICE_LINKED' | 'DEVICE_RELEASED' | 'DEACTIVATED' | 'REACTIVATED';
  at: string;
  number: string;
  area: string | null;
  position: string | null;
  asset_code: string | null;
  user: string | null;
}

export const extensionService = {
  list: async (params: { site_id?: number; asset_id?: string; inactive?: boolean } = {}): Promise<Extension[]> =>
    (await client.get('/extensions', { params: { ...params, inactive: params.inactive || undefined } })).data,
  create: async (site_id: number, input: ExtensionInput): Promise<Extension> => (await client.post('/extensions', { site_id, ...input })).data,
  /** `row_version` travels as If-Match (api/rowVersion.ts). */
  update: async (id: number, input: ExtensionInput & { row_version: number }): Promise<Extension> => (await client.patch(`/extensions/${id}`, input)).data,
  setActive: async (id: number, active: boolean, row_version: number): Promise<Extension> => (await client.patch(`/extensions/${id}`, { active, row_version })).data,
  history: async (id: number): Promise<ExtensionEvent[]> => (await client.get(`/extensions/${id}/history`)).data,
};

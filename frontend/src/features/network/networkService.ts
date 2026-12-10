import client from '../../api/axios';

export const INTERFACE_KINDS = ['ETHERNET', 'WIFI', 'ADAPTER', 'OTHER'] as const;
export type InterfaceKind = (typeof INTERFACE_KINDS)[number];
/** RESERVED: the DHCP server always gives it the same address; STATIC: typed in the device; DHCP: changes, so it is not kept. */
export const IP_MODES = ['RESERVED', 'STATIC', 'DHCP'] as const;
export type IpMode = (typeof IP_MODES)[number];

export interface InterfaceInput {
  kind: InterfaceKind;
  mac: string | null;
  ip_mode: IpMode;
  ip: string | null;
  notes: string | null;
}

export interface NetworkInterface extends InterfaceInput {
  id: number;
  asset_id: string;
  /** The address it had in the site it left. */
  previous_ip: string | null;
  site_id: number | null;
  /** Its site has ranges and the address is in none of them. */
  out_of_range: boolean;
  row_version: number;
}

export interface ListedInterface extends NetworkInterface {
  asset_code: string;
  hostname: string | null;
  asset_type: string | null;
  site: string | null;
}

export interface RangeInput {
  name: string;
  cidr: string;
  vlan: number | null;
  notes: string | null;
}

export interface NetworkRange extends RangeInput {
  id: number;
  site_id: number;
  site: string;
  row_version: number;
}

const BASE = '/network';

export const networkService = {
  page: async (params: { q?: string; site_id?: number; skip: number; limit: number }): Promise<{ total: number; items: ListedInterface[] }> =>
    (await client.get(`${BASE}/interfaces`, { params })).data,
  ofAsset: async (assetId: string): Promise<NetworkInterface[]> => (await client.get(`${BASE}/assets/${assetId}/interfaces`)).data,
  add: async (assetId: string, input: InterfaceInput): Promise<NetworkInterface> => (await client.post(`${BASE}/assets/${assetId}/interfaces`, input)).data,
  /** `row_version` travels as If-Match (api/rowVersion.ts). */
  update: async (id: number, input: InterfaceInput & { row_version: number }): Promise<NetworkInterface> => (await client.patch(`${BASE}/interfaces/${id}`, input)).data,
  remove: async (id: number): Promise<void> => { await client.delete(`${BASE}/interfaces/${id}`); },
  ranges: async (): Promise<NetworkRange[]> => (await client.get(`${BASE}/ranges`)).data,
  createRange: async (site_id: number, input: RangeInput): Promise<NetworkRange> => (await client.post(`${BASE}/ranges`, { site_id, ...input })).data,
  updateRange: async (id: number, input: RangeInput & { row_version: number }): Promise<NetworkRange> => (await client.patch(`${BASE}/ranges/${id}`, input)).data,
  removeRange: async (id: number): Promise<void> => { await client.delete(`${BASE}/ranges/${id}`); },
};

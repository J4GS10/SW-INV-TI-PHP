import client from '../../api/axios';
import type { MergeApi } from '../../components/MergeDialog';

/** A component of the master catalog: a processor, an operating system, a graphics card… entered once. */
export interface CatalogComponent {
  id: number;
  specification_type: number;
  specification_name: string;
  manufacturer: string;
  family: string;
  generation: string | null;
  model: string | null;
  /** What every screen shows and what the asset keeps as its value. */
  name: string;
  active: boolean;
  merged_into: number | null;
  assets: number;
  models: number;
  row_version: number;
}

export interface ComponentInput {
  manufacturer: string;
  family: string;
  generation: string | null;
  model: string | null;
}

export interface CatalogSpecType {
  id: number;
  name: string;
  active: number;
}

export type UsageLevel = 'manufacturer' | 'family' | 'generation' | 'model';

export interface ComponentUsage {
  component_id: number | null;
  manufacturer: string;
  family: string | null;
  generation: string | null;
  model: string | null;
  name: string | null;
  assets: number;
  people: number;
}

/** `COMPONENT_ALREADY_EXISTS:<id>` names the component that already exists, so the screen can pick it. */
export const existingComponentId = (error: unknown): number | null => {
  const detail = (error as { response?: { data?: { detail?: unknown } } })?.response?.data?.detail;
  const match = typeof detail === 'string' ? /^COMPONENT_ALREADY_EXISTS:(\d+)$/.exec(detail) : null;
  return match ? Number(match[1]) : null;
};

export const componentService = {
  types: async (): Promise<CatalogSpecType[]> => (await client.get('/components/types')).data,
  list: async (specification_type?: number, inactive = false): Promise<CatalogComponent[]> =>
    (await client.get('/components', { params: { specification_type, inactive: inactive || undefined } })).data,
  create: async (specification_type: number, input: ComponentInput): Promise<CatalogComponent> =>
    (await client.post('/components', { specification_type, ...input })).data,
  /** `row_version` travels as If-Match (api/rowVersion.ts). */
  update: async (id: number, input: ComponentInput & { row_version: number }): Promise<CatalogComponent> =>
    (await client.patch(`/components/${id}`, input)).data,
  setActive: async (id: number, active: boolean, row_version: number): Promise<CatalogComponent> =>
    (await client.patch(`/components/${id}`, { active, row_version })).data,
  merges: {
    preview: async (from, into) => (await client.get(`/components/${from}/merge/${into}`)).data,
    merge: async (from, into) => (await client.post(`/components/${from}/merge`, { into })).data,
  } satisfies MergeApi,
  usage: async (specification_type: number, level: UsageLevel, site_id?: number): Promise<ComponentUsage[]> =>
    (await client.get('/components/usage', { params: { specification_type, level, site_id } })).data,
};

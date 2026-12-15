import client from '../../api/axios';

export type DuplicateKind = 'supplier' | 'brand' | 'model' | 'component' | 'person';

export interface QualityItem {
  type: 'asset' | 'person' | 'model' | 'extension';
  id: string;
  title: string;
  detail: string | null;
}

/** Records to complete or that do not add up; the low ones do not count as pending. */
export interface QualityCheck {
  key: string;
  severity: 'high' | 'medium' | 'low';
  total: number;
  items: QualityItem[];
}

export interface PairSide {
  id: string;
  name: string;
  /** What tells it apart: the tax id, the brand, the type or the e-mail. */
  detail: string | null;
  active: boolean;
}

/** Two records that look like the same one; `from` is the one suggested to disappear. */
export interface DuplicatePair {
  kind: DuplicateKind;
  from: PairSide;
  into: PairSide;
}

export interface SetAsidePair extends DuplicatePair {
  by: string;
  at: string | null;
}

/** Each role receives only what it can put in order. */
export interface DataQuality {
  pending: number;
  checks: QualityCheck[];
  duplicates: { kind: DuplicateKind; total: number; pairs: DuplicatePair[] }[];
  set_aside: SetAsidePair[];
}

const body = (p: DuplicatePair) => ({ kind: p.kind, one: p.from.id, other: p.into.id });

export const dataQualityService = {
  get: async (): Promise<DataQuality> => (await client.get<DataQuality>('/data-quality')).data,
  markDistinct: async (pair: DuplicatePair): Promise<void> => { await client.post('/data-quality/distinct', body(pair)); },
  restore: async (pair: DuplicatePair): Promise<void> => { await client.post('/data-quality/distinct/restore', body(pair)); },
};

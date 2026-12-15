import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, expect, test, vi } from 'vitest';

const { service, dialog } = vi.hoisted(() => ({ service: { get: vi.fn(), markDistinct: vi.fn(), restore: vi.fn() }, dialog: vi.fn() }));
vi.mock('react-i18next', () => {
  const t = (key: string, p?: Record<string, unknown>) => (p ? `${key} ${Object.values(p).join(' ')}` : key);
  return { useTranslation: () => ({ t, i18n: { language: 'es' } }), initReactI18next: { type: '3rdParty', init: () => undefined } };
});
vi.mock('notistack', () => { const enqueueSnackbar = vi.fn(); return { useSnackbar: () => ({ enqueueSnackbar }) }; });
vi.mock('../../hooks/useLiveRefresh', () => ({ useLiveRefresh: () => undefined }));
vi.mock('../../components/ui', () => ({ PageHeader: ({ title }: { title: string }) => <h1>{title}</h1> }));
vi.mock('./dataQualityService', () => ({ dataQualityService: service }));
vi.mock('./PairMergeDialog', () => ({ PairMergeDialog: (p: unknown) => { dialog(p); return null; } }));

import { DataQualityPage } from './DataQualityPage';

const side = (id: string, name: string, active = true) => ({ id, name, detail: null, active });
const pair = { kind: 'supplier', from: side('2', 'Intelaf, S.A.'), into: side('1', 'Intelaf') };
const purchasing = { pending: 1, checks: [], duplicates: [{ kind: 'supplier', total: 1, pairs: [pair] }], set_aside: [] };
const show = () => render(<MemoryRouter><DataQualityPage/></MemoryRouter>);
const button = (action: string, from = 'Intelaf, S.A.', into = 'Intelaf') => screen.findByRole('button', { name: `quality.actions_for quality.${action} ${from} ${into}` });

beforeEach(() => { vi.clearAllMocks(); service.markDistinct.mockResolvedValue(undefined); });

test('a technician sees only what to complete, with no tabs', async () => {
  service.get.mockResolvedValue({ pending: 1, checks: [{ key: 'ip_out_of_range', severity: 'medium', total: 1, items: [{ type: 'asset', id: 'a', title: 'LAP-1', detail: '10.0.0.1' }] },
    { key: 'assets_without_serial', severity: 'medium', total: 0, items: [] }], duplicates: [], set_aside: [] });
  show();
  fireEvent.click(await screen.findByRole('button', { name: /ip_out_of_range/ }));
  expect((await screen.findByRole('link', { name: 'LAP-1 · 10.0.0.1' })).getAttribute('href')).toBe('/activos/LAP-1');
  expect(screen.queryByRole('tab')).toBeNull();
  expect(screen.queryByText(/assets_without_serial/)).toBeNull();
});

test('a pair that is not the same is set aside and the list is read again', async () => {
  service.get.mockResolvedValueOnce(purchasing).mockResolvedValue({ ...purchasing, pending: 0, duplicates: [{ kind: 'supplier', total: 0, pairs: [] }], set_aside: [{ ...pair, by: 'ana', at: null }] });
  show();
  fireEvent.click(await button('distinct'));
  expect(await screen.findByText('quality.no_duplicates')).toBeTruthy();
  expect(service.markDistinct).toHaveBeenCalledWith(pair);
  fireEvent.click(screen.getByRole('tab', { name: /set_aside/ }));
  fireEvent.click(await button('restore'));
  await waitFor(() => expect(service.restore).toHaveBeenCalled());
});

test('merges in the direction shown, which can be swapped', async () => {
  service.get.mockResolvedValue(purchasing);
  show();
  fireEvent.click(await screen.findByRole('button', { name: 'quality.swap Intelaf, S.A.' }));
  fireEvent.click(await button('merge', 'Intelaf', 'Intelaf, S.A.'));
  expect(dialog.mock.calls[0][0].pair).toMatchObject({ from: { id: '1' }, into: { id: '2' } });
});

test('a deactivated record can only be the one that disappears', async () => {
  service.get.mockResolvedValue({ ...purchasing, duplicates: [{ kind: 'supplier', total: 1, pairs: [{ ...pair, from: side('2', 'Intelaf, S.A.', false) }] }] });
  show();
  await button('merge');
  expect(screen.queryByRole('button', { name: /quality.swap/ })).toBeNull();
});

test('whoever has nothing to review is told so, instead of an empty page', async () => {
  service.get.mockResolvedValue({ pending: 0, checks: [], duplicates: [], set_aside: [] });
  show();
  expect(await screen.findByText('quality.all_good')).toBeTruthy();
});

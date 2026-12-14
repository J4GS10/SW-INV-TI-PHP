import { beforeEach, expect, test, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MergeDialog, type MergePreview } from './MergeDialog';

const snackbar = vi.hoisted(() => ({ enqueueSnackbar: vi.fn() }));
vi.mock('notistack', () => ({ useSnackbar: () => snackbar }));

const duplicate = { id: 1, name: 'Intelaf' };
const options = [duplicate, { id: 2, name: 'Intelaf SA' }, { id: 3, name: 'Otro' }];
const api = { preview: vi.fn<(from: number, into: number) => Promise<MergePreview>>(), merge: vi.fn() };
const onClose = vi.fn();

const open = async (preview: MergePreview) => {
  api.preview.mockResolvedValue(preview);
  render(<MergeDialog from={duplicate} options={options} api={api} onClose={onClose}/>);
  fireEvent.mouseDown(screen.getByRole('combobox'));
  fireEvent.click(screen.getByRole('option', { name: 'Intelaf SA' }));
  await waitFor(() => expect(api.preview).toHaveBeenCalledWith(1, 2));
};
const confirm = () => screen.getByRole<HTMLButtonElement>('button', { name: 'catalog_center.merge_confirm' });

beforeEach(() => { vi.clearAllMocks(); });

test('cannot confirm before seeing the preview, and the duplicate is not offered as its own target', () => {
  render(<MergeDialog from={duplicate} options={options} api={api} onClose={onClose}/>);
  expect(confirm().disabled).toBe(true);
  fireEvent.mouseDown(screen.getByRole('combobox'));
  expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(['Intelaf SA', 'Otro']);
});

test('keeps the data of the target unless the other one is chosen', async () => {
  const preview = { conteos: { 'INV_ACTIVO.PRV_Proveedor': 4 }, total: 4, fields: [{ key: 'email', from: 'a@x', into: 'b@x' }, { key: 'tax_id', from: '123', into: null }] };
  api.merge.mockResolvedValue({});
  await open(preview);
  const [keep, take] = await screen.findAllByRole<HTMLInputElement>('radio');
  expect(keep?.checked).toBe(true);
  fireEvent.click(take as HTMLInputElement);
  fireEvent.click(confirm());
  await waitFor(() => expect(onClose).toHaveBeenCalledWith(true));
  expect(api.merge).toHaveBeenCalledWith(1, 2, preview, ['email']);
});

test('a clash is named and stops the merge', async () => {
  await open({ conteos: {}, total: 0, clashes: [{ kind: 'document', name: 'F-1', from: 'ING-1', into: 'ING-2' }] });
  expect(await screen.findByText('merge.clash.document')).toBeTruthy();
  expect(confirm().disabled).toBe(true);
});

test('people have text ids, and it says which account is deactivated', async () => {
  const people = { preview: vi.fn<(from: string, into: string) => Promise<MergePreview>>(), merge: vi.fn() };
  people.preview.mockResolvedValue({ conteos: {}, total: 0, account: { kept: 'ana', deactivated: 'ana2' } });
  render(<MergeDialog from={{ id: 'a-1', name: 'Ana 2' }} options={[{ id: 'b-2', name: 'Ana' }]} api={people} onClose={onClose}/>);
  fireEvent.mouseDown(screen.getByRole('combobox'));
  fireEvent.click(screen.getByRole('option', { name: 'Ana' }));
  expect(await screen.findByText('merge.account_deactivated')).toBeTruthy();
  expect(people.preview).toHaveBeenCalledWith('a-1', 'b-2');
});

test('if somebody changed one of the two, it shows them again', async () => {
  api.merge.mockRejectedValue({ isAxiosError: true, response: { status: 412, data: { detail: 'RECORD_CHANGED_BY_ANOTHER_USER' } } });
  await open({ conteos: {}, total: 0 });
  await waitFor(() => expect(confirm().disabled).toBe(false));
  fireEvent.click(confirm());
  await waitFor(() => expect(api.preview).toHaveBeenCalledTimes(2));
  expect(onClose).not.toHaveBeenCalled();
});

test('with a server search it offers what the server found for the text, never the duplicate itself', async () => {
  const people = { preview: vi.fn<(from: string, into: string) => Promise<MergePreview>>(), merge: vi.fn() };
  people.preview.mockResolvedValue({ conteos: {}, total: 0 });
  const search = vi.fn((q: string) => Promise.resolve(q === 'ana' ? [{ id: 'a-1', name: 'Ana 2' }, { id: 'z-9', name: 'Ana Zelaya' }] : []));
  render(<MergeDialog from={{ id: 'a-1', name: 'Ana 2' }} search={search} api={people} onClose={onClose}/>);

  const box = screen.getByRole('combobox');
  fireEvent.change(box, { target: { value: 'a' } });
  expect(search).not.toHaveBeenCalled();
  fireEvent.change(box, { target: { value: 'ana' } });
  expect(await screen.findByRole('option', { name: 'Ana Zelaya' })).toBeTruthy();
  expect(search).toHaveBeenCalledTimes(1);
  expect(search.mock.calls[0]?.[0]).toBe('ana');
  expect(screen.getAllByRole('option').map((o) => o.textContent)).toEqual(['Ana Zelaya']);
  fireEvent.click(screen.getByRole('option', { name: 'Ana Zelaya' }));
  await waitFor(() => expect(people.preview).toHaveBeenCalledWith('a-1', 'z-9'));
});

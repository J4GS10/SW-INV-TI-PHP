import { beforeEach, expect, test, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { Activo } from '../../types/inventory';
import { assetService } from './assetService';
import { HostnameSwapDialog } from './HostnameSwapDialog';
import { HostnameTakenHint } from './HostnameTakenHint';

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }));
vi.mock('./assetService', () => ({ assetService: { searchActivos: vi.fn(), swapHostname: vi.fn() } }));

const service = vi.mocked(assetService);
const asset = (id: string, hostname: string | null, extra: Partial<Activo> = {}) => ({ ACT_Activo: id, ACT_Codigo_Interno: `EQ-${id}`, ACT_Hostname: hostname, row_version: 3, ...extra }) as Activo;
const page = (items: Activo[]) => ({ items, total: items.length, page: 1, per_page: 50 });

beforeEach(() => { vi.clearAllMocks(); });

test('shows how each device ends up and swaps on confirmation', async () => {
  const [a, b] = [asset('1', 'PC-A'), asset('2', 'PC-B')];
  const swapped = { ...a, ACT_Hostname: 'PC-B', row_version: 4 };
  service.swapHostname.mockResolvedValue({ asset: swapped, other: b });
  const onClose = vi.fn();
  render(<HostnameSwapDialog asset={a} initialOther={b} onClose={onClose} />);

  expect(screen.getByRole('status').textContent).toBe('EQ-1: PC-A → PC-BEQ-2: PC-B → PC-A');
  expect(service.swapHostname).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'hostname_swap.confirm' }));
  await waitFor(() => expect(onClose).toHaveBeenCalledWith(swapped));
  expect(service.swapHostname).toHaveBeenCalledWith(a, b);
});

test('two devices without a name have nothing to swap', () => {
  render(<HostnameSwapDialog asset={asset('1', null)} initialOther={asset('2', null)} onClose={vi.fn()} />);
  expect((screen.getByRole('button', { name: 'hostname_swap.confirm' }) as HTMLButtonElement).disabled).toBe(true);
});

test('offers the swap only when the owner of the name is visible and in service', async () => {
  service.searchActivos.mockResolvedValue(page([asset('3', 'PC-B-OLD'), asset('2', 'PC-B')]));
  const { unmount } = render(<HostnameTakenHint asset={asset('1', 'PC-A')} hostname=" pc-b " onSwapped={vi.fn()} />);
  expect(await screen.findByRole('button', { name: 'hostname_swap.offer' })).toBeTruthy();
  unmount();

  service.searchActivos.mockResolvedValue(page([asset('2', 'PC-B', { ACT_Baja_Fecha: '2026-01-01' })]));
  render(<HostnameTakenHint asset={asset('1', 'PC-A')} hostname="PC-B" onSwapped={vi.fn()} />);
  await waitFor(() => expect(service.searchActivos).toHaveBeenCalledTimes(2));
  expect(screen.queryByRole('button')).toBeNull();
});

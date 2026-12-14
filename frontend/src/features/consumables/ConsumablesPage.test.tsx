import { beforeEach, expect, test, vi } from 'vitest';
import { act, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { ConsumablesPage } from './ConsumablesPage';
import { consumableService } from './consumableService';
import type { Consumible } from '../../types/consumables';
import type { LiveChange } from '../../api/liveUpdates';
import { PREFERENCIAS_POR_DEFECTO, PreferenciasContext, type PreferenciasContextType } from '../../context/preferencias-context';

const preferencias: PreferenciasContextType = {
  preferencias: PREFERENCIAS_POR_DEFECTO, cargadas: true, cambiarTema: () => undefined,
  mostrarGuia: () => false, marcarGuiaVista: () => undefined, desactivarGuias: () => undefined,
};
const listeners = new Set<(change: LiveChange) => void>();

// The same function on every render, as notistack does: a new one would change `load` and reload without end.
const snackbar = { enqueueSnackbar: vi.fn() };
vi.mock('notistack', () => ({ useSnackbar: () => snackbar }));
vi.mock('../../context/auth-context', () => ({ useAuth: () => ({ user: { role: 'TECNICO', sub: 'tecnico' } }) }));
vi.mock('../../components/confirm-context', () => ({ useConfirm: () => vi.fn() }));
vi.mock('../../api/liveUpdates', () => ({
  liveUpdates: { subscribe: (l: (change: LiveChange) => void) => { listeners.add(l); return () => listeners.delete(l); } },
}));
vi.mock('./consumableService', () => ({ consumableService: { list: vi.fn() } }));

const item = (id: number, name: string) => ({
  CON_Consumible: id, CON_Nombre: name, CON_Unidad: 'unidad', CON_Stock_Actual: 5, CON_Stock_Minimo: 1, CON_Activo: true, bajo_stock: false,
} as Consumible);
const deferred = <T,>() => {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((r) => { resolve = r; });
  return { promise, resolve };
};

beforeEach(() => {
  vi.clearAllMocks();
  listeners.clear();
});

test('a late answer from an earlier load does not replace the newer list', async () => {
  const first = deferred<Consumible[]>();
  const second = deferred<Consumible[]>();
  vi.mocked(consumableService.list).mockReturnValueOnce(first.promise).mockReturnValue(second.promise);
  render(<PreferenciasContext.Provider value={preferencias}><MemoryRouter><ConsumablesPage /></MemoryRouter></PreferenciasContext.Provider>);

  // Someone adds a consumable while the first load is still on its way: the screen asks again.
  act(() => listeners.forEach((l) => l({ resource: 'consumibles' })));
  await waitFor(() => expect(vi.mocked(consumableService.list).mock.calls.length).toBeGreaterThanOrEqual(2));
  await act(async () => second.resolve([item(1, 'Cable'), item(2, 'Toner nuevo')]));
  expect(await screen.findByText('Toner nuevo')).toBeInTheDocument();

  // The first answer, without the new consumable, arrives last.
  await act(async () => first.resolve([item(1, 'Cable')]));
  expect(screen.getByText('Toner nuevo')).toBeInTheDocument();
});

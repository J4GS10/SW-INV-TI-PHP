import { beforeEach, expect, test, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { PersonaResumen } from '../../types/users';
import { CountryChangeDialog } from './CountryChangeDialog';

const mocks = vi.hoisted(() => ({ assets: vi.fn(), change: vi.fn(), areas: vi.fn(), worth: vi.fn(), enqueueSnackbar: vi.fn() }));
vi.mock('notistack', () => ({ useSnackbar: () => mocks }));
vi.mock('./personService', () => ({ personService: { asignacionesVigentes: mocks.assets, changeCountry: mocks.change } }));
vi.mock('../operations/movementService', () => ({ movementService: { getAreas: mocks.areas } }));
vi.mock('../accounting/accountingService', () => ({ accountingService: { asset: mocks.worth } }));
vi.mock('../../components/ui/DateField', () => ({ DateField: () => null }));

const person = { PER_Persona: 'p-1', row_version: 3 } as unknown as PersonaResumen;
const onClose = vi.fn();
const confirm = () => screen.getByRole<HTMLButtonElement>('button', { name: 'country_change.confirm' });
const chooseSite = () => {
  fireEvent.mouseDown(screen.getByRole('combobox', { name: /country_change.site/ }));
  fireEvent.click(screen.getByRole('option', { name: 'Quito' }));
};

beforeEach(() => {
  vi.clearAllMocks();
  mocks.assets.mockResolvedValue([{ MOV_Movimiento: 'm1', ACT_Activo: 'a1', activo: { ACT_Codigo_Interno: 'LAP-1', ACT_Hostname: null } },
    { MOV_Movimiento: 'm2', ACT_Activo: 'a2', activo: { ACT_Codigo_Interno: 'LAP-2', ACT_Hostname: null } }]);
  mocks.areas.mockResolvedValue([{ ARE_Area: 7, SED_Sede: 2, ruta: 'Quito › TI' }, { ARE_Area: 8, SED_Sede: 1, ruta: 'Guatemala › TI' }]);
  mocks.worth.mockResolvedValue({ asset: { currency: 'USD', site_id: 1 }, totals: [{ currency: 'USD', acquisition_cost: '1200.00', book_value: '800.00' }] });
  mocks.change.mockResolvedValue(undefined);
  render(<CountryChangeDialog person={person} sites={[{ SED_Sede: 2, SED_Nombre: 'Quito', pais_iso: 'EC' }]} onClose={onClose}/>);
});

test('the equipment stays with its country unless it is marked', async () => {
  await screen.findByLabelText('LAP-1');
  expect(confirm().disabled).toBe(true);
  chooseSite();
  fireEvent.click(confirm());
  await waitFor(() => expect(onClose).toHaveBeenCalledWith(true));
  expect(mocks.change).toHaveBeenCalledWith('p-1', expect.objectContaining({ site: 2, area: null, transfer: [], row_version: 3 }));
});

const chooseArea = () => {
  fireEvent.mouseDown(screen.getByRole('combobox', { name: /country_change.area/ }));
  fireEvent.click(screen.getByRole('option', { name: 'Quito › TI' }));
};
const choosePrice = async (option: RegExp) => {
  fireEvent.mouseDown(await screen.findByRole('combobox', { name: /country_change.price_of/ }));
  fireEvent.click(screen.getByRole('option', { name: option }));
};

test('another agreed amount is written by hand', async () => {
  fireEvent.click(await screen.findByLabelText('LAP-1'));
  chooseSite();
  chooseArea();
  await choosePrice(/OTHER/);
  expect(confirm().disabled).toBe(true);
  fireEvent.change(screen.getByRole('spinbutton', { name: /country_change.price_amount/ }), { target: { value: '750.50' } });
  fireEvent.click(confirm());
  await waitFor(() => expect(mocks.change).toHaveBeenCalledWith('p-1',
    expect.objectContaining({ transfer: [{ asset: 'a1', basis: 'OTHER', amount: '750.50', currency: 'USD' }] })));
});

test('what already belongs to the new country has no price', async () => {
  mocks.worth.mockResolvedValue({ asset: { currency: 'USD', site_id: 2 }, totals: [] });
  fireEvent.click(await screen.findByLabelText('LAP-1'));
  chooseSite();
  chooseArea();
  await screen.findByText(/country_change.price_not_needed/);
  // El botón se habilita cuando terminó de cargar todo (sede, área, valores): un clic antes no hace nada.
  await waitFor(() => expect(confirm().disabled).toBe(false));
  fireEvent.click(confirm());
  await waitFor(() => expect(mocks.change).toHaveBeenCalledWith('p-1', expect.objectContaining({ transfer: [{ asset: 'a1' }] })));
});

test('what is transferred needs an area of the new site and an agreed price', async () => {
  fireEvent.click(await screen.findByLabelText('LAP-2'));
  chooseSite();
  expect(confirm().disabled).toBe(true);
  fireEvent.mouseDown(screen.getByRole('combobox', { name: /country_change.area/ }));
  expect(screen.queryByRole('option', { name: 'Guatemala › TI' })).toBeNull();
  fireEvent.click(screen.getByRole('option', { name: 'Quito › TI' }));
  expect(confirm().disabled).toBe(true);
  await choosePrice(/BOOK_VALUE/);
  await waitFor(() => expect(confirm().disabled).toBe(false));
  fireEvent.click(confirm());
  await waitFor(() => expect(mocks.change).toHaveBeenCalledWith('p-1', expect.objectContaining({ area: 7, transfer: [{ asset: 'a2', basis: 'BOOK_VALUE' }] })));
});

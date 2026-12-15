import { beforeEach, expect, test, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { CrossCountryPrice } from './CrossCountryPrice';

const mocks = vi.hoisted(() => ({ worth: vi.fn(), report: vi.fn(), role: { canAdminInventory: true }, enqueueSnackbar: vi.fn() }));
vi.mock('notistack', () => ({ useSnackbar: () => mocks }));
vi.mock('../../hooks/usePermissions', () => ({ usePermissions: () => mocks.role }));
vi.mock('../../hooks/useSedes', () => ({ useSedes: () => ({ sedes: [{ SED_Sede: 1, SED_Nombre: 'Guatemala', pais_iso: 'GT' },
  { SED_Sede: 2, SED_Nombre: 'Guatemala Norte', pais_iso: 'GT' }, { SED_Sede: 3, SED_Nombre: 'Lima', pais_iso: 'PE' }] }) }));
vi.mock('../accounting/accountingService', () => ({ accountingService: { asset: mocks.worth, transferReport: mocks.report } }));
vi.mock('../../components/file-preview/file-preview-context', () => ({ useFilePreview: () => ({ showBlob: vi.fn() }) }));

const onChange = vi.fn();

beforeEach(() => {
  vi.clearAllMocks();
  mocks.role.canAdminInventory = true;
  mocks.worth.mockResolvedValue({ asset: { currency: 'USD', site_id: 1 }, totals: [{ currency: 'USD', acquisition_cost: '1200.00', book_value: '800.00' }] });
});

test('within the same country nothing is asked', () => {
  render(<CrossCountryPrice asset="a1" code="LAP-1" from={1} to={2} onChange={onChange}/>);
  expect(screen.queryByRole('combobox')).toBeNull();
  expect(onChange).toHaveBeenCalledWith({ crosses: false, price: {} });
});

test('administration agrees the price, a gift included', async () => {
  render(<CrossCountryPrice asset="a1" code="LAP-1" from={1} to={3} onChange={onChange}/>);
  fireEvent.mouseDown(await screen.findByRole('combobox', { name: /country_change.price_of/ }));
  fireEvent.click(screen.getByRole('option', { name: /NO_CHARGE/ }));
  await waitFor(() => expect(onChange).toHaveBeenLastCalledWith({ crosses: true, price: { basis: 'NO_CHARGE', currency: 'USD' } }));
});

test('whoever sees no amounts is told that administration records it', () => {
  mocks.role.canAdminInventory = false;
  render(<CrossCountryPrice asset="a1" code="LAP-1" from={1} to={3} onChange={onChange}/>);
  expect(screen.getByText('operations.cross_country.admin_only')).toBeTruthy();
  expect(mocks.worth).not.toHaveBeenCalled();
  expect(onChange).toHaveBeenCalledWith({ crosses: true, price: null });
});

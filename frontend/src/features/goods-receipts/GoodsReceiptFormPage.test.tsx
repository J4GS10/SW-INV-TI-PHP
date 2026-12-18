import { beforeEach, expect, test, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { LocalizationProvider } from '@mui/x-date-pickers/LocalizationProvider';
import { AdapterDayjs } from '@mui/x-date-pickers/AdapterDayjs';
import { GoodsReceiptFormPage } from './GoodsReceiptFormPage';
import { goodsReceiptService, type OriginRequirements } from './goodsReceiptService';
import { PREFERENCIAS_POR_DEFECTO, PreferenciasContext, type PreferenciasContextType } from '../../context/preferencias-context';

const preferencias: PreferenciasContextType = {
  preferencias: PREFERENCIAS_POR_DEFECTO, cargadas: true, cambiarTema: () => undefined,
  mostrarGuia: () => false, marcarGuiaVista: () => undefined, desactivarGuias: () => undefined,
};
// Stable references: the page loads its data again when they change.
const stable = vi.hoisted(() => ({ snackbar: { enqueueSnackbar: () => undefined }, sites: { sedes: [{ SED_Sede: 7, SED_Nombre: 'Lima', pais_iso: 'PE', moneda: 'PEN' }], loading: false, unica: null } }));
vi.mock('notistack', () => ({ useSnackbar: () => stable.snackbar }));
vi.mock('../../context/auth-context', () => ({ useAuth: () => ({ user: { role: 'COMPRAS', sub: 'compras' } }) }));
vi.mock('../../hooks/useSedes', () => ({ useSedes: () => stable.sites }));
vi.mock('../../hooks/useUnsavedChanges', () => ({ useUnsavedChanges: () => undefined }));
vi.mock('../../hooks/useFormDraft', () => ({ useFormDraft: () => ({ clear: () => undefined }) }));
vi.mock('../../components/ui', async (original) => ({ ...(await original<typeof import('../../components/ui')>()), DraftNotice: () => null }));
vi.mock('../procurement/procurementService', () => ({ procurementService: { listProveedores: vi.fn().mockResolvedValue([{ PRV_Proveedor: 3, PRV_Nombre: 'Intelaf' }, { PRV_Proveedor: 4, PRV_Nombre: 'Max' }]) } }));
vi.mock('./goodsReceiptService', async (original) => ({
  ...(await original<typeof import('./goodsReceiptService')>()),
  goodsReceiptService: { formContext: vi.fn(), register: vi.fn(), attach: vi.fn(), documentExists: vi.fn().mockResolvedValue(false),
    supplierContext: vi.fn().mockResolvedValue(null) },
}));

const service = vi.mocked(goodsReceiptService);
const rules = (on: Partial<OriginRequirements>): OriginRequirements => ({
  purchase_order: false, invoice: false, supplier: false, book_value: false, replaced_asset: false, attachment: false, donor: false, ...on,
});
const type = (label: RegExp, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const save = () => screen.getByRole('button', { name: 'goods_receipt.save' });

beforeEach(async () => {
  vi.clearAllMocks();
  service.formContext.mockResolvedValue({
    site_id: 7, received_date: '2026-01-05', supplier_id: 3, currency: 'GTQ', origin_id: null,
    origins: [
      { id: 1, code: 'COMPRA', name: 'Compra', requirements: rules({ purchase_order: true, invoice: true, supplier: true, book_value: true }) },
      { id: 2, code: 'DONACION', name: 'Donación', requirements: rules({ donor: true, attachment: true }) },
    ],
  });
  service.register.mockResolvedValue({ id: 1, code: 'ING-1' } as never);
  renderPage();
  await waitFor(() => expect(screen.getByLabelText(/goods_receipt\.origin/)).toHaveTextContent(/Compra|COMPRA/));
});

function renderPage() {
  render(<PreferenciasContext.Provider value={preferencias}><LocalizationProvider dateAdapter={AdapterDayjs}><MemoryRouter><GoodsReceiptFormPage /></MemoryRouter></LocalizationProvider></PreferenciasContext.Provider>);
}

test('a purchase needs an order of the country of the site and uses its currency', async () => {
  type(/goods_receipt\.document/, 'F-1');
  type(/goods_receipt\.item/, 'Laptop');
  type(/goods_receipt\.unit_cost/, '10.00');
  type(/goods_receipt\.purchase_order/, 'OCGT260007');
  expect(screen.getByText('goods_receipt.errors.order_country')).toBeInTheDocument();
  expect(save()).toBeDisabled();

  type(/goods_receipt\.purchase_order/, 'oc pe 25-0007');
  expect(screen.getByText('goods_receipt.warnings.PURCHASE_ORDER_YEAR_DIFFERS')).toBeInTheDocument();
  fireEvent.click(save());
  await waitFor(() => expect(service.register).toHaveBeenCalled());
  expect(service.register.mock.calls[0][0]).toMatchObject({ origin_id: 1, supplier_id: 3, purchase_order: 'OCPE250007', currency: 'PEN', donor: null, replaced_asset_id: null });
});

test('a donation asks for the donor and the document, and sends neither supplier nor cost', async () => {
  fireEvent.mouseDown(screen.getByRole('combobox', { name: /goods_receipt\.origin/ }));
  fireEvent.click((await screen.findAllByRole('option'))[1]);
  expect(screen.queryByLabelText(/goods_receipt\.supplier/)).toBeNull();
  expect(screen.queryByLabelText(/goods_receipt\.unit_cost/)).toBeNull();

  type(/goods_receipt\.donor/, 'Fundación');
  type(/goods_receipt\.item/, 'Laptop');
  expect(save()).toBeDisabled();
  const file = new File(['x'], 'acta.pdf', { type: 'application/pdf' });
  fireEvent.change(document.querySelector('input[type=file]') as HTMLInputElement, { target: { files: [file] } });
  fireEvent.click(save());
  await waitFor(() => expect(service.attach).toHaveBeenCalledWith(1, file));
  const sent = service.register.mock.calls[0][0];
  expect(sent).toMatchObject({ origin_id: 2, supplier_id: null, document_number: null, purchase_order: null, donor: 'Fundación' });
  expect(sent.lines[0].unit_cost).toBe('0');
});

test('a suggestion that arrives after the person chose a supplier does not replace it', async () => {
  cleanup();
  const context = await service.formContext.mock.results[0].value;
  let answer: (value: typeof context) => void = () => undefined;
  service.formContext.mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
  renderPage();
  const supplier = screen.getByRole('combobox', { name: /goods_receipt\.supplier/ });
  fireEvent.change(supplier, { target: { value: 'Max' } });
  fireEvent.click(await screen.findByRole('option', { name: 'Max' }));
  expect(supplier).toHaveValue('Max');
  await act(async () => { answer(context); });
  expect(supplier).toHaveValue('Max');
});

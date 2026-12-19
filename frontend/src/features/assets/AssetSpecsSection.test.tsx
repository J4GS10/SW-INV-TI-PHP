import { beforeEach, expect, test, vi } from 'vitest';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { EspecificacionTipo } from '../../api/catalogoService';
import { AssetSpecsSection } from './AssetSpecsSection';

const { add, rule } = vi.hoisted(() => ({
  add: vi.fn(),
  rule: (id: number, nombre: string, tipo_dato: EspecificacionTipo['tipo_dato'], extra: Partial<EspecificacionTipo> = {}): EspecificacionTipo =>
    ({ TES_Tipo_Especificacion: id, nombre, unidad: null, obligatoria: false, valores: [], orden: id, tipo_dato, minimo: null, maximo: null, ...extra }),
}));

vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }));
vi.mock('../../components/confirm-context', () => ({ useConfirm: () => vi.fn() }));
vi.mock('../component-catalog/useComponents', () => ({ useCatalogSpecTypes: () => new Set([3]) }));
vi.mock('../component-catalog/ComponentField', () => ({ ComponentField: ({ label }: { label: string }) => <div>catalogo:{label}</div> }));
vi.mock('./assetService', () => ({
  assetService: {
    getEspecificaciones: vi.fn().mockResolvedValue([{ ESP_Especificacion: 9, TES_Tipo_Especificacion: 2, TES_Nombre: 'Tipo de disco', TES_Unidad_Medida: null, ESP_Valor: 'SSD' }]),
    getTiposEspecificacion: vi.fn().mockResolvedValue([
      { TES_Tipo_Especificacion: 1, TES_Nombre: 'Tipo de RAM', TES_Unidad_Medida: null },
      { TES_Tipo_Especificacion: 2, TES_Nombre: 'Tipo de disco', TES_Unidad_Medida: null },
      { TES_Tipo_Especificacion: 3, TES_Nombre: 'Procesador', TES_Unidad_Medida: null },
      { TES_Tipo_Especificacion: 6, TES_Nombre: 'RAM', TES_Unidad_Medida: 'GB' },
      { TES_Tipo_Especificacion: 24, TES_Nombre: 'Impresión a color', TES_Unidad_Medida: null },
    ]),
    addEspecificacion: (...args: unknown[]) => add(...args),
  },
}));
vi.mock('../../api/catalogoService', () => ({
  catalogoConfigService: {
    especificacionesPorTipo: vi.fn().mockResolvedValue({
      // The laptop (type 1) asks for these; «Impresión a color» only comes from the printer (type 5).
      1: [rule(3, 'Procesador', 'CATALOG', { orden: 10 }), rule(6, 'RAM', 'NUMBER', { unidad: 'GB', minimo: 1, maximo: 4096, orden: 20 }),
        rule(1, 'Tipo de RAM', 'LIST', { valores: ['DDR4', 'DDR5'], orden: 30 }), rule(2, 'Tipo de disco', 'LIST', { valores: ['SSD', 'HDD'], orden: 50 })],
      5: [rule(24, 'Impresión a color', 'BOOLEAN')],
    }),
  },
}));

beforeEach(() => add.mockReset().mockResolvedValue({}));

const chooseType = async (name: string) => {
  fireEvent.mouseDown(await screen.findByRole('combobox', { name: 'assets.specs.type' }));
  fireEvent.click(await screen.findByRole('option', { name: new RegExp(`^${name}`) }));
};

test('a closed list is picked, never typed, so the server cannot reject it', async () => {
  render(<AssetSpecsSection assetId="a1" assetTypeId={1} canEdit/>);
  await chooseType('Tipo de RAM');
  fireEvent.mouseDown(screen.getByRole('combobox', { name: 'assets.specs.value' }));
  const options = within(screen.getByRole('listbox')).getAllByRole('option').map((o) => o.textContent);
  expect(options).toEqual(['DDR4', 'DDR5']);
  fireEvent.click(screen.getByRole('option', { name: 'DDR5' }));
  fireEvent.click(screen.getByRole('button', { name: 'common.add' }));
  await waitFor(() => expect(add).toHaveBeenCalledWith('a1', 1, 'DDR5'));
});

test('a number shows its unit apart and is not sent with the unit typed in', async () => {
  render(<AssetSpecsSection assetId="a1" assetTypeId={1} canEdit/>);
  await chooseType('RAM');
  const field = screen.getByRole('textbox', { name: 'assets.specs.value' });
  expect(screen.getByText('GB')).toBeTruthy();
  fireEvent.change(field, { target: { value: '16 GB' } });
  expect(screen.getByText('catalogs.models.defaults_not_a_number')).toBeTruthy();
  expect((screen.getByRole('button', { name: 'common.add' }) as HTMLButtonElement).disabled).toBe(true);
  fireEvent.change(field, { target: { value: '16' } });
  fireEvent.click(screen.getByRole('button', { name: 'common.add' }));
  await waitFor(() => expect(add).toHaveBeenCalledWith('a1', 6, '16'));
});

test('what the type asks for comes first, one already recorded is not offered, and yes/no is a choice', async () => {
  render(<AssetSpecsSection assetId="a1" assetTypeId={1} canEdit/>);
  fireEvent.mouseDown(await screen.findByRole('combobox', { name: 'assets.specs.type' }));
  const names = (await screen.findAllByRole('option')).map((o) => o.textContent);
  expect(names).toEqual(['assets.specs.asked', 'Procesador', 'RAM (GB)', 'Tipo de RAM', 'assets.specs.others', 'Impresión a color']);
  fireEvent.click(screen.getByRole('option', { name: 'Impresión a color' }));
  fireEvent.mouseDown(screen.getByRole('combobox', { name: 'assets.specs.value' }));
  expect(within(screen.getByRole('listbox')).getAllByRole('option').map((o) => o.textContent)).toEqual(['common.yes', 'common.no']);
});

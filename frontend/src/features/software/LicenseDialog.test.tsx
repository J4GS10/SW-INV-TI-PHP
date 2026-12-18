import { expect, test, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import type { CatalogoItem } from '../../api/catalogoService';
import type { Licencia, Software } from '../../types/software';
import { LicenseDialog } from './LicenseDialog';

const item = (id: number, codigo: string): CatalogoItem => ({ id, codigo, nombre: codigo, extras: {} } as unknown as CatalogoItem);
const listas: Record<string, () => CatalogoItem[]> = {
  'metodos-activacion': () => [item(1, 'SERIAL'), item(2, 'CUENTA')],
  'formas-conteo': () => [item(5, 'EQUIPO')],
  'modelos-comerciales': () => [item(9, 'PERPETUA')],
};
const cargadas: Record<string, CatalogoItem[]> = {};
/** A live reload of the catalogues: same records, new lists. */
const recargar = () => { for (const [clave, lista] of Object.entries(listas)) cargadas[clave] = lista(); };
recargar();
const catalogos: Record<string, () => CatalogoItem[]> = Object.fromEntries(Object.keys(listas).map((c) => [c, () => cargadas[c]]));
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }));
vi.mock('../../hooks/useCatalogo', () => ({ useCatalogo: (clave: string) => ({ items: catalogos[clave](), loading: false, reload: vi.fn() }) }));
vi.mock('./softwareService', () => ({ softwareService: {} }));
vi.mock('./CredentialsEditor', () => ({ CredentialsEditor: () => null }));
vi.mock('../../components/ui/DateField', () => ({ DateField: () => null }));
vi.mock('../../components/CatalogField', () => ({
  CatalogField: ({ clave, label, value, onChange }: { clave: string; label: string; value: number | null; onChange: (v: number, i: CatalogoItem) => void }) => {
    const primero = catalogos[clave]()[0];
    return <button type="button" aria-label={label} data-value={value ?? ''} onClick={() => onChange(primero.id, primero)}>{label}</button>;
  },
}));

const soft = { SOF_Software: 3, SOF_Nombre: 'Editor' } as unknown as Software;

test('a catalogue reload while the form is open keeps the chosen activation method', () => {
  const { rerender } = render(<LicenseDialog open softwarePreseleccionado={soft} onClose={vi.fn()}/>);
  const metodo = () => screen.getByRole('button', { name: 'software.activation_method' });
  fireEvent.click(metodo());
  expect(metodo().dataset.value).toBe('1');
  recargar();
  rerender(<LicenseDialog open softwarePreseleccionado={soft} onClose={vi.fn()}/>);
  expect(metodo().dataset.value).toBe('1');
});

test('editing resolves the saved method, and opening a new licence starts empty', () => {
  const lic = { LIC_Licencia: 7, MAC_Metodo_Activacion: 2, LIC_Claves_Total: 0 } as unknown as Licencia;
  const { rerender } = render(<LicenseDialog open licenciaToEdit={lic} onClose={vi.fn()}/>);
  const metodo = () => screen.getByRole('button', { name: 'software.activation_method' });
  expect(metodo().dataset.value).toBe('2');
  rerender(<LicenseDialog open={false} licenciaToEdit={null} onClose={vi.fn()}/>);
  rerender(<LicenseDialog open softwarePreseleccionado={soft} licenciaToEdit={null} onClose={vi.fn()}/>);
  expect(metodo().dataset.value).toBe('');
});

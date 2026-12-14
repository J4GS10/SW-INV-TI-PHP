import { describe, expect, it } from 'vitest';
import i18next from 'i18next';
import es from '../locales/es.json';
import en from '../locales/en.json';
import it_ from '../locales/it.json';
import { quantityWithUnit } from './catalogLabels';

const traductor = async (lng: string, translation: object) => {
  const i = i18next.createInstance();
  await i.init({ lng, resources: { [lng]: { translation } }, interpolation: { escapeValue: false } });
  return i.t;
};

describe('quantityWithUnit', () => {
  it('pone la unidad del sistema en plural y en el idioma de la pantalla', async () => {
    const tEs = await traductor('es', es);
    expect(quantityWithUnit(tEs, 6, 'unidad')).toBe('6 unidades');
    expect(quantityWithUnit(tEs, 1, 'unidad')).toBe('1 unidad');
    expect(quantityWithUnit(tEs, 0, 'Caja')).toBe('0 cajas');
    const tEn = await traductor('en', en);
    expect(quantityWithUnit(tEn, 6, 'caja')).toBe('6 boxes');
    expect(quantityWithUnit(tEn, 1, 'paquete')).toBe('1 pack');
    const tIt = await traductor('it', it_);
    expect(quantityWithUnit(tIt, 3, 'rollo')).toBe('3 rotoli');
  });

  it('muestra tal cual la unidad que agregó un usuario', async () => {
    const tEs = await traductor('es', es);
    expect(quantityWithUnit(tEs, 4, 'resma')).toBe('4 resma');
    expect(quantityWithUnit(tEs, 4, null)).toBe('4');
  });
});

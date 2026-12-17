import { beforeAll, describe, expect, it } from 'vitest';

import i18n from '../i18n';
import { fiscalCategoryLabel, storedReason } from './storedText';

describe('texts stored in Spanish', () => {
  beforeAll(async () => { await i18n.changeLanguage('en'); });

  it('reads the reasons written by the system in the language of the app', () => {
    expect(storedReason(i18n.t, 'Salida de la persona (offboarding)')).toBe('Employee departure');
    expect(storedReason(i18n.t, 'Cambio de sede')).toBe('Site changed');
  });
  it('leaves what a person wrote as it is', () => {
    expect(storedReason(i18n.t, 'Se mojó: ver foto. Urgente')).toBe('Se mojó: ver foto. Urgente');
    expect(fiscalCategoryLabel(i18n.t, 'Cómputo propio')).toBe('Cómputo propio');
  });
  it('translates the fiscal categories that come with the system', () => {
    expect(fiscalCategoryLabel(i18n.t, 'Equipo de computación')).toBe('Computer equipment');
  });
});

import { afterEach, describe, expect, it, vi } from 'vitest';
import { punteroFino } from './puntero';

describe('punteroFino', () => {
  afterEach(() => vi.unstubAllGlobals());
  const conPuntero = (grueso: boolean) => vi.stubGlobal('matchMedia', (q: string) => ({ matches: grueso && q === '(pointer: coarse)' }));

  it('en un celular (toque) no enfoca solo: el teclado no tapa la cámara ni el formulario', () => {
    conPuntero(true);
    expect(punteroFino()).toBe(false);
  });
  it('en la PC (ratón o lector de códigos) sí enfoca el campo', () => {
    conPuntero(false);
    expect(punteroFino()).toBe(true);
  });
});

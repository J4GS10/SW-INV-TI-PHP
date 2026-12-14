import { describe, expect, it } from 'vitest';
import es from '../../../locales/es.json';
import en from '../../../locales/en.json';
import it_ from '../../../locales/it.json';

// Mismas credenciales que RegistroCatalogos::CREDENCIALES (backend): cada una agrega un interruptor «Pide…»
// y un campo con su nombre en el método. Sin traducción, la pantalla mostraba la clave interna.
const CREDENCIALES = ['usuario', 'secreto', 'serial', 'clave', 'servidor', 'archivo', 'dispositivo'];
const columnas = CREDENCIALES.flatMap((c) => {
  const C = c[0].toUpperCase() + c.slice(1);
  return [`MAC_Pide_${C}`, `MAC_Etiqueta_${C}`];
});

describe('etiquetas de los campos extra de los catálogos', () => {
  it.each([['es', es], ['en', en], ['it', it_]] as const)('los métodos de activación tienen sus etiquetas en %s', (_idioma, textos) => {
    const extras = textos.catalog_center.extras as Record<string, string>;
    for (const col of columnas) expect(extras[col], col).toBeTruthy();
  });

  it('los tres idiomas traducen los mismos campos extra', () => {
    const claves = (x: object) => Object.keys(x).sort();
    expect(claves(en.catalog_center.extras)).toEqual(claves(es.catalog_center.extras));
    expect(claves(it_.catalog_center.extras)).toEqual(claves(es.catalog_center.extras));
  });
});

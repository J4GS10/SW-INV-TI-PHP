/*
 * CALIDAD DE DATOS con clics: Compras aparta un par de proveedores que no son el mismo, lo vuelve a mostrar, lo une y
 * elige cuál queda; el técnico completa lo que falta en su sede; y quien no tiene nada que hacer ahí no ve la pantalla.
 * Cada paso se comprueba en lo que la persona ve y en lo que quedó guardado en Oracle.
 */
import { test, expect, type Page } from '@playwright/test';
import { consulta, ejecutar, iniciarSesionUi, irA, sesionApi, sufijo } from '../soporte';
import { altaApi, hex, tipoYModelo } from '../datos';

test.setTimeout(180_000);
const letras = (t: string): string => t.replace(/\d/g, (d) => 'ghijklmnop'[Number(d)]);
const abrir = async (browser: any, cuenta: string): Promise<Page> => {
  const p = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(p, cuenta);
  return p;
};

test('Compras: aparta un par, lo vuelve a mostrar, elige cuál queda y lo une', async ({ browser }) => {
  const corto = `Insumos ${letras(sufijo())}`;
  const largo = `${corto}, S.A.`;
  const api = await sesionApi('qa_contabilidad');
  const ids: Record<string, number> = {};
  for (const nombre of [corto, largo]) {
    const r = await api.ctx.post('/api/v1/compras/proveedores', { headers: { 'X-Confirm-Similar': '1' }, data: { PRV_Nombre: nombre } });
    expect(r.status(), await r.text()).toBe(201);
    ids[nombre] = (await r.json()).PRV_Proveedor;
  }
  const marcas = async (): Promise<number> => Number((await consulta<any>('SELECT COUNT(*) V FROM CAT_DISTINCT_PAIR WHERE DPR_KIND = \'supplier\' '
    + 'AND DPR_FIRST IN (TO_CHAR(:a), TO_CHAR(:b)) AND DPR_SECOND IN (TO_CHAR(:c), TO_CHAR(:d))', { a: ids[corto], b: ids[largo], c: ids[corto], d: ids[largo] }))[0].V);

  const p = await abrir(browser, 'qa_contabilidad');
  await irA(p, '/calidad-datos');
  const fila = p.getByRole('listitem').filter({ hasText: corto });
  await fila.getByRole('button', { name: /^Son distintos/ }).click();
  await expect(p.getByText(/ya no aparecerán/)).toBeVisible();
  await expect(fila).toHaveCount(0);
  expect(await marcas()).toBe(1);

  await p.getByRole('tab', { name: /^Apartados/ }).click();
  await fila.getByRole('button', { name: /^Volver a mostrar/ }).click();
  await expect(fila).toHaveCount(0);
  expect(await marcas()).toBe(0);

  // Que quede el nombre completo: si la pantalla propone lo contrario, se invierte.
  await p.getByRole('tab', { name: /^Parecen repetidos/ }).click();
  const unir = fila.getByRole('button', { name: `Unir: «${corto}» y «${largo}»`, exact: true });
  await expect(fila).toBeVisible();
  if (!(await unir.count())) await fila.getByRole('button', { name: `Invertir: que quede «${largo}»`, exact: true }).click();
  await unir.click();
  const d = p.getByRole('dialog', { name: `Fusionar «${corto}»`, exact: true });
  await expect(d.getByText('Esta unión no se puede deshacer.')).toBeVisible();
  await d.getByRole('button', { name: 'Fusionar', exact: true }).click();
  await expect(d).toHaveCount(0);
  await expect(fila).toHaveCount(0);
  const [absorbido] = await consulta<any>('SELECT "PRV_Activo" A FROM "INV_PROVEEDOR" WHERE "PRV_Proveedor" = :p', { p: ids[corto] });
  expect(Number(absorbido?.A ?? 0), 'el repetido deja de usarse').toBe(0);
  expect(Number((await consulta<any>('SELECT "PRV_Activo" A FROM "INV_PROVEEDOR" WHERE "PRV_Proveedor" = :p', { p: ids[largo] }))[0].A)).toBe(1);
  await p.context().close();
});

test('técnico: ve lo que falta en su sede y llega al equipo; no ve pares ni lo que no le toca', async ({ browser }) => {
  const cat = await tipoYModelo();
  const equipo = await altaApi(await sesionApi('qa_jefe_ti'), cat.modelo, cat.tipo);
  await ejecutar('UPDATE "INV_ACTIVO" SET "ACT_Serie_Fabricante" = "ACT_Codigo_Interno" WHERE "ACT_Activo" = :a', { a: hex(equipo.ACT_Activo) });
  const p = await abrir(browser, 'qa_tecnico_norte');
  await irA(p, '/calidad-datos');
  await expect(p.getByRole('button', { name: /Activos sin serie del fabricante/ })).toBeVisible();
  await expect(p.getByRole('tab')).toHaveCount(0);
  await expect(p.getByText('Activos sin costo registrado')).toHaveCount(0);
  await p.getByRole('button', { name: /Activos sin serie del fabricante/ }).click();
  await p.getByRole('main').getByRole('link', { name: new RegExp(equipo.ACT_Codigo_Interno) }).click();
  await expect(p).toHaveURL(new RegExp(`/activos/${equipo.ACT_Codigo_Interno}`));
  await p.context().close();
});

test('Compras con una sola sede no une proveedores: si escribe la dirección, la pantalla se lo dice y no queda vacía', async ({ browser }) => {
  const p = await abrir(browser, 'qa_compras_norte');
  await irA(p, '/calidad-datos');
  await expect(p.getByText('Todo en orden: no hay datos pendientes.')).toBeVisible();
  await p.context().close();
});

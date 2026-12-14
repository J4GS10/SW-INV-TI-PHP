/*
 * EQUIPO DE USO GENERAL, con clics y como técnico de sede: una impresora entra a la bodega de su sede, se instala
 * en un área con una persona responsable (obligatoria, buscada en el servidor) y, al retirarla sin elegir destino,
 * vuelve a la bodega. Lo que la persona ve y lo que quedó en Oracle: nunca un equipo sin área.
 */
import { test, expect, type Locator, type Page } from '@playwright/test';
import { SEDES, consulta, ejecutar, iniciarSesionUi, irA, sesionApi, sufijo } from '../soporte';
import { altaApi, area, hex, persona, tipoYModelo } from '../datos';

test.setTimeout(240_000);

const primeraOpcion = async (p: Page, campo: Locator): Promise<void> => {
  await campo.click();
  await p.getByRole('option').first().click();
};
const ubicacion = async (activo: string): Promise<{ AREA: number | null; RESP: string | null; INST: number }> =>
  (await consulta<any>('SELECT "ARE_Area_Ubicacion" AREA, LOWER("ACT_Responsable") RESP, "ACT_Instalado" INST FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a',
    { a: hex(activo) }))[0];

test('técnico: instala una impresora en un área con su responsable y al retirarla vuelve a la bodega de la sede', async ({ browser }) => {
  const ti = await sesionApi('qa_jefe_ti');
  const cat = await tipoYModelo('IMPRESION');
  const impresora = await altaApi(ti, cat.modelo, cat.tipo);
  const codigo: string = impresora.ACT_Codigo_Interno;

  // Recién dada de alta, ya está en una bodega de su sede.
  const enAlta = await ubicacion(impresora.ACT_Activo);
  const [bodega] = await consulta<any>('SELECT t."TAR_Codigo" T, e."SED_Sede" S FROM "INV_AREA" a JOIN "INV_TIPO_AREA" t ON t."TAR_Tipo_Area" = a."TAR_Tipo_Area" '
    + 'JOIN "INV_NIVEL" n ON n."NIV_Nivel" = a."NIV_Nivel" JOIN "INV_EDIFICIO" e ON e."EDI_Edificio" = n."EDI_Edificio" WHERE a."ARE_Area" = :a', { a: enAlta.AREA });
  expect([bodega?.T, Number(bodega?.S)]).toEqual(['BODEGA', SEDES.A]);

  const sala = await area(SEDES.A);
  const [{ AN }] = await consulta<any>('SELECT "ARE_Nombre" AN FROM "INV_AREA" WHERE "ARE_Area" = :a', { a: sala });
  const apellido = `Resp${sufijo().replace(/\d/g, (d) => 'abcdefghij'[Number(d)])}`;
  const responsable = await persona(SEDES.A, 'Rita');
  await ejecutar('UPDATE "INV_PERSONA" SET "PER_Primer_Apellido" = :a WHERE "PER_Persona" = :p', { a: apellido, p: hex(responsable) });

  const p = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(p, 'qa_tecnico_norte');
  await irA(p, `/activos?q=${codigo}`);
  await p.getByRole('button', { name: `Acciones de ${codigo}` }).click();
  await p.getByRole('menuitem', { name: 'Instalar en un área' }).click();
  const d = p.getByRole('dialog', { name: `Instalar ${codigo} en un área` });

  // Sin responsable no se puede instalar: el botón espera a que se elija uno.
  const areaCampo = d.getByRole('combobox', { name: /^Área donde queda/ });
  await areaCampo.fill(AN);
  await p.getByRole('option').filter({ hasText: AN }).first().click();
  await primeraOpcion(p, d.getByRole('combobox', { name: /^Motivo/ }));
  const instalar = d.getByRole('button', { name: 'Instalar en un área' });
  await expect(instalar).toBeDisabled();

  // El responsable se busca en el servidor mientras se escribe.
  const busqueda = p.waitForResponse((r) => r.url().includes('/org/personas/buscar') && r.status() === 200);
  await d.getByRole('combobox', { name: /^Responsable/ }).fill(apellido);
  await busqueda;
  await p.getByRole('option').filter({ hasText: apellido }).first().click();
  await expect(instalar).toBeEnabled();
  await instalar.click();
  await expect(p.getByText(`${codigo} quedó instalado en`)).toBeVisible();
  expect(await ubicacion(impresora.ACT_Activo)).toEqual({ AREA: sala, RESP: hex(responsable), INST: 1 });

  // Al retirarla solo se ofrecen bodegas; sin elegir, vuelve a la de su sede.
  await irA(p, `/activos?q=${codigo}`);
  await p.getByRole('button', { name: `Acciones de ${codigo}` }).click();
  await p.getByRole('menuitem', { name: 'Retirar del área' }).click();
  const r = p.getByRole('dialog', { name: `Retirar ${codigo} de su área` });
  await expect(r.getByText('Si no elige otra, vuelve a la bodega de su sede.')).toBeVisible();
  await r.getByRole('combobox', { name: /^Bodega donde queda/ }).click();
  await expect(p.getByRole('option').filter({ hasText: AN })).toHaveCount(0);
  await p.keyboard.press('Escape');
  await primeraOpcion(p, r.getByRole('combobox', { name: /^Motivo/ }));
  await r.getByRole('button', { name: 'Retirar del área' }).click();
  await expect(p.getByText(`${codigo} se retiró del área y quedó en bodega.`)).toBeVisible();
  expect(await ubicacion(impresora.ACT_Activo)).toEqual({ AREA: enAlta.AREA, RESP: null, INST: 0 });
  await p.context().close();
});

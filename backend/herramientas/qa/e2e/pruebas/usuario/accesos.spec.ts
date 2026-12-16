/*
 * MENOS CLICS: lo que se registra a diario se abre desde «Mis tareas» o Ctrl+K con su formulario listo, y un pendiente
 * lleva al caso concreto. El administrador del sistema ve el estado del servidor sin salir del sistema.
 */
import { test, expect, type Browser, type Page } from '@playwright/test';
import { SEDES, ejecutar, iniciarSesionUi, irA, sesionApi } from '../soporte';
import { altaApi, persona, tipoYModelo } from '../datos';

test.setTimeout(180_000);
const abrir = async (browser: Browser, cuenta: string): Promise<Page> => {
  const p = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(p, cuenta);
  return p;
};

test('un clic desde «Mis tareas» abre el formulario, y al cerrarlo no vuelve a abrirse', async ({ browser }) => {
  const p = await abrir(browser, 'qa_admin_ti');
  for (const [boton, dialogo] of [['Abrir mantenimiento', /mantenimiento|ticket/i], ['Registrar movimiento', /movimiento|asign/i], ['Entrega de puesto', /Entrega de puesto/]] as const) {
    await irA(p, '/inicio');
    await p.getByRole('main').getByRole(boton === 'Entrega de puesto' ? 'button' : 'link', { name: boton }).click();
    const d = p.getByRole('dialog', { name: dialogo });
    await expect(d).toBeVisible();
    await p.keyboard.press('Escape');
    await expect(d).toHaveCount(0);
    expect(p.url()).not.toContain('crear=1');
  }
  await p.keyboard.press('Control+k');
  await p.getByRole('textbox', { name: /Busque un activo/ }).fill('Abrir mantenimiento');
  await p.keyboard.press('Enter');
  await expect(p.getByRole('dialog', { name: /mantenimiento|ticket/i })).toBeVisible();
});

test('un mantenimiento atrasado se abre desde los pendientes, directo al caso', async ({ browser }) => {
  const api = await sesionApi('qa_admin_ti');
  const cat = await tipoYModelo('COMPUTO');
  const equipo = await altaApi(api, cat.modelo, cat.tipo);
  const tipos = await (await api.ctx.get('/api/v1/mantenimiento/tipos')).json();
  const r = await api.ctx.post('/api/v1/mantenimiento/', { data: { ACT_Activo: equipo.ACT_Activo, PER_Persona_Solicita: await persona(SEDES.A), TMA_Tipo_Mantenimiento: tipos[0].TMA_Tipo_Mantenimiento, MAN_Descripcion_Falla: 'No enciende' } });
  expect(r.status(), await r.text()).toBe(201);
  const ticket = (await r.json()).MAN_Mantenimiento as string;
  await ejecutar('UPDATE "INV_MANTENIMIENTO" SET "MAN_Fecha_Ingreso" = "MAN_Fecha_Ingreso" - 4000 WHERE "MAN_Mantenimiento" = :m', { m: ticket.replace(/-/g, '') });

  const p = await abrir(browser, 'qa_admin_ti');
  await irA(p, `/mantenimiento?ver=${ticket}`);
  const detalle = p.getByRole('dialog');
  await expect(detalle.getByText(equipo.ACT_Codigo_Interno).first()).toBeVisible();
  await expect(detalle.getByText('No enciende').first()).toBeVisible();
  await p.keyboard.press('Escape');
  await expect(detalle).toHaveCount(0);

  // La fila entera abre el caso, sin buscar el icono; los filtros quedan en la dirección.
  await irA(p, `/mantenimiento?estado=abierto&q=${equipo.ACT_Codigo_Interno}`);
  await p.getByRole('row').filter({ hasText: equipo.ACT_Codigo_Interno }).getByText('No enciende').click();
  await expect(p.getByRole('dialog').getByText('No enciende').first()).toBeVisible();
});

test('el administrador del sistema ve el estado del servidor; los demás no', async ({ browser }, info) => {
  const p = await abrir(browser, 'qa_superadmin');
  await irA(p, '/config/estado');
  await expect(p.getByRole('heading', { name: 'Estado del sistema' })).toBeVisible();
  await expect(p.getByText('Correo', { exact: true })).toBeVisible();
  await expect(p.getByRole('table', { name: 'Estado de los servicios' }).getByText('Base de datos', { exact: true })).toBeVisible();
  await p.screenshot({ path: info.outputPath('estado-del-sistema.png'), fullPage: true });

  const ti = await sesionApi('qa_admin_ti');
  expect((await ti.ctx.get('/api/v1/gov/system-status')).status()).toBe(403);
});

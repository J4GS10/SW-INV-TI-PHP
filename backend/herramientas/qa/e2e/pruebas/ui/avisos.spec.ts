/*
 * Mejora 11: el técnico de la sede fija el mínimo de un consumible desde «Mínimos y avisos», una salida lo
 * deja por debajo y el aviso le llega a su campana una sola vez; al abrirlo queda leído.
 */
import { test, expect } from '@playwright/test';
import { SEDES, iniciarSesionUi, irA, sesionApi, sufijo } from '../soporte';

test('fijar un mínimo y ver el aviso en la campana', async ({ page }) => {
  test.setTimeout(120_000);
  const admin = await sesionApi('qa_admin_ti_norte');
  const tecnico = await sesionApi('qa_avisos_tecnico');
  const nombre = `Tóner aviso E2E ${sufijo()}`;
  const alta = await admin.ctx.post('/api/v1/consumibles', { data: { CON_Nombre: nombre, CON_Stock_Actual: 10, CON_Stock_Minimo: 0, SED_Sede: SEDES.A } });
  expect(alta.status()).toBe(201);
  const consumible = (await alta.json()) as { CON_Consumible: number };

  // El técnico recibe el stock bajo por defecto (su rol); se asegura por si la cuenta cambió sus preferencias.
  const pref = await tecnico.ctx.put('/api/v1/me/avisos', { data: { items: [{ kind: 'consumable_low', reset: true }] } });
  expect(pref.status()).toBe(200);

  await iniciarSesionUi(page, 'qa_avisos_tecnico');
  await irA(page, '/consumibles');
  // Como lo haría la persona: lo busca (la lista pagina y la base de pruebas acumula consumibles de otras corridas).
  await page.getByPlaceholder('Buscar', { exact: true }).fill(nombre);
  await page.getByRole('button', { name: `Mínimos y avisos: ${nombre}` }).click();
  const dialogo = page.getByRole('dialog', { name: new RegExp(`Mínimos y avisos de ${nombre}`) });
  await dialogo.getByLabel('Stock objetivo').fill('20');
  await dialogo.getByLabel('Mínimo como % del objetivo').fill('25');
  await expect(dialogo.getByText('Mínimo que rige: 5')).toBeVisible();
  await dialogo.getByRole('button', { name: 'Guardar' }).click();
  await expect(dialogo).toHaveCount(0);

  // La salida cruza el mínimo: el aviso llega por Mercure a la campana sin recargar la página.
  const salida = await tecnico.ctx.post(`/api/v1/consumibles/${consumible.CON_Consumible}/salida`, { data: { MOC_Cantidad: 6, MOC_Motivo: 'E2E' } });
  expect(salida.status()).toBe(201);
  const campana = page.getByRole('button', { name: /Avisos: \d+ sin leer/ });
  await expect(campana).toBeVisible({ timeout: 20_000 });
  await campana.click();
  const aviso = page.getByRole('button', { name: new RegExp(`Stock bajo: ${nombre}`) });
  await expect(aviso).toBeVisible();

  // Sigue bajando: no se repite.
  await tecnico.ctx.post(`/api/v1/consumibles/${consumible.CON_Consumible}/salida`, { data: { MOC_Cantidad: 1, MOC_Motivo: 'Uso en taller' } });
  const bandeja = (await (await tecnico.ctx.get('/api/v1/me/notificaciones')).json()) as { items: { title: string }[] };
  expect(bandeja.items.filter((n) => n.title.includes(nombre))).toHaveLength(1);

  // Abrirlo lo marca como leído y lleva a Consumibles. La página ya está en /consumibles, así que la URL no
  // sirve de espera: se espera la respuesta de la marca de leído antes de consultar la bandeja.
  const leida = page.waitForResponse((r) => r.request().method() === 'POST' && /\/me\/notificaciones\/\d+\/leida$/.test(r.url()));
  await aviso.click();
  expect((await leida).status()).toBe(200);
  await expect(page).toHaveURL(/\/consumibles/);
  const despues = (await (await tecnico.ctx.get('/api/v1/me/notificaciones')).json()) as { items: { title: string; read: boolean }[] };
  expect(despues.items.find((n) => n.title.includes(nombre))?.read).toBe(true);
});

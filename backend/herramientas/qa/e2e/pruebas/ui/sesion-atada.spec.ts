/*
 * La sesión pertenece al navegador que la abrió (DPoP, RFC 9449): quien copie la cookie a otro equipo no entra, y la
 * persona sigue trabajando sin notarlo. En cada navegador, porque la llave depende de lo que cada uno sabe guardar.
 */
import { test, expect } from '@playwright/test';
import { consulta, iniciarSesionUi, recargar, usuario } from '../soporte';

test('una cookie de sesión copiada a otro navegador no sirve, y la sesión original continúa', async ({ page, context, browser }) => {
  await iniciarSesionUi(page, 'qa_tecnico_norte');
  const atadas = await consulta<{ N: number }>(
    'SELECT COUNT(*) N FROM "SYS_SESION" WHERE "SES_KEY_THUMBPRINT" IS NOT NULL AND "USU_Usuario" = (SELECT "USU_Usuario" FROM "INV_USUARIO" WHERE "USU_Username" = :u)',
    { u: usuario('qa_tecnico_norte').username });
  expect(Number(atadas[0].N), 'este navegador ata su sesión').toBeGreaterThan(0);

  // La llave existe y ni la propia página puede sacarla del navegador.
  const exportable = await page.evaluate(async () => {
    const abrir = indexedDB.open('iti-session');
    const bd = await new Promise<IDBDatabase>((ok, mal) => { abrir.onsuccess = () => ok(abrir.result); abrir.onerror = () => mal(abrir.error); });
    const leer = bd.transaction('keys').objectStore('keys').get('browser');
    const par = await new Promise<CryptoKeyPair>((ok, mal) => { leer.onsuccess = () => ok(leer.result); leer.onerror = () => mal(leer.error); });
    return crypto.subtle.exportKey('pkcs8', par.privateKey).then(() => 'sí', () => 'no');
  });
  expect(exportable).toBe('no');

  const robadas = (await context.cookies()).filter((c) => c.name === 'rtk');
  expect(robadas).toHaveLength(1);
  const otro = await browser.newContext({ ignoreHTTPSErrors: true });
  await otro.addCookies(robadas);
  const directo = await otro.request.post('/api/v1/login/refresh');
  expect([directo.status(), (await directo.json()).detail]).toEqual([401, 'SESSION_KEY_REQUIRED']);
  // Tampoco abriendo el sistema, con la llave propia de ese navegador.
  await otro.addCookies(robadas);
  const intruso = await otro.newPage();
  await intruso.goto('/');
  await expect(intruso).toHaveURL(/\/login/);
  await otro.close();

  // Al recargar, el navegador ya sabe qué firmar: ninguna renovación empieza con un rechazo.
  const rechazos: number[] = [];
  page.on('response', (r) => { if (r.url().includes('/login/refresh') && r.status() !== 200) rechazos.push(r.status()); });
  await recargar(page);
  await expect(page).not.toHaveURL(/\/login/);
  await recargar(page);
  await expect(page).not.toHaveURL(/\/login/);
  expect(rechazos).toEqual([]);
});

test('varias pestañas del mismo navegador comparten la sesión', async ({ page, context }) => {
  await iniciarSesionUi(page, 'qa_tecnico_norte');
  const pestanas = await Promise.all([context.newPage(), context.newPage(), context.newPage()]);
  await Promise.all(pestanas.map((p) => p.goto('/')));
  for (const p of pestanas) await expect(p.getByRole('button', { name: /Expandir menú|Contraer menú/ }).first()).toBeAttached();
  await Promise.all([page, ...pestanas].map((p) => p.reload()));
  for (const p of [page, ...pestanas]) await expect(p).not.toHaveURL(/\/login/);
});

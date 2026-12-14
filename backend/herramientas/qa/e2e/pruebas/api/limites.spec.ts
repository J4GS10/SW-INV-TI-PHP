/*
 * Límites de peticiones con los valores de PRODUCCIÓN (docker-compose.yml): inicio de sesión 5 por minuto por
 * cuenta e IP (RATE_LIMIT_LOGIN) y 30 por minuto por IP sumando cuentas (RATE_LIMIT_LOGIN_IP, como recomienda
 * OWASP); el resto de la API, 100 por minuto y usuario (RATE_LIMIT_DEFAULT). Ventana fija: con 5/minute se
 * atienden 5 y el sexto recibe 429. Cada intento suma en todos sus contadores.
 *
 * Solo corre con QA_LIMITES=produccion, que hace que e2e.sh no suba los límites de la API de prueba:
 *   AISLADO=SI QA_LIMITES=produccion bash herramientas/qa/e2e.sh --project=api pruebas/api/limites.spec.ts
 * Todas las peticiones salen del contenedor de Playwright: para la API es una sola IP (el Caddy de prueba es
 * proxy de confianza y pasa la real). Cada prueba empieza con una ventana nueva.
 */
import { test, expect } from '@playwright/test';
import { contextoApi, sesionApi, sufijo } from '../soporte';

test.skip(process.env.QA_LIMITES !== 'produccion', 'Requiere los límites de producción (QA_LIMITES=produccion).');

const POR_CUENTA = 5;
const POR_IP = 30;
const POR_USUARIO = 100;
const ventanaNueva = () => new Promise((r) => setTimeout(r, 61_000));

async function intento(api: Awaited<ReturnType<typeof contextoApi>>, usuario: string): Promise<number> {
  return (await api.post('/api/v1/login/access-token', { form: { username: usuario, password: 'Incorrecta.123' } })).status();
}

test('fuerza bruta contra una cuenta: 429 pasado el límite por cuenta, sin bloquear a otra cuenta de la misma IP', async () => {
  test.setTimeout(150_000);
  await ventanaNueva();
  const api = await contextoApi();
  const victima = `bruto_${sufijo()}`;
  const codigos: number[] = [];
  for (let i = 0; i < POR_CUENTA + 3; i++) codigos.push(await intento(api, victima));
  test.info().annotations.push({ type: 'códigos', description: codigos.join(',') });
  expect(codigos.slice(0, POR_CUENTA), 'los intentos dentro del límite reciben el error genérico').toEqual(Array(POR_CUENTA).fill(400));
  expect(codigos.slice(POR_CUENTA), 'pasado el límite, 429').toEqual(Array(3).fill(429));
  // Un compañero detrás de la misma IP (oficina con NAT) que se equivoca sigue siendo atendido.
  expect(await intento(api, `colega_${sufijo()}`), 'otra cuenta de la misma IP').toBe(400);
});

test('rociado de contraseñas: el techo por IP corta aunque cada intento sea contra otra cuenta', async () => {
  test.setTimeout(150_000);
  await ventanaNueva();
  const api = await contextoApi();
  const codigos: number[] = [];
  for (let i = 0; i < POR_IP + 5; i++) codigos.push(await intento(api, `rociado_${sufijo()}`));
  test.info().annotations.push({ type: 'códigos', description: codigos.join(',') });
  expect(codigos.slice(0, POR_IP).every((c) => c === 400), 'dentro del techo, error genérico').toBe(true);
  expect(codigos.slice(POR_IP), 'pasado el techo de la IP, 429').toEqual(Array(5).fill(429));
});

test('abuso de la API: un usuario autenticado recibe 429 pasado el límite por minuto, sin 5xx', async () => {
  test.setTimeout(150_000);
  await ventanaNueva();
  const s = await sesionApi('qa_contabilidad');
  const codigos: number[] = [];
  for (let i = 0; i < POR_USUARIO + 30; i++) codigos.push((await s.ctx.get('/api/v1/me')).status());
  const atendidas = codigos.filter((c) => c === 200).length;
  test.info().annotations.push({ type: 'atendidas', description: `${atendidas} de ${codigos.length}` });
  expect(codigos.every((c) => c === 200 || c === 429), 'solo 200 o 429').toBe(true);
  expect(atendidas, 'atendidas en el minuto').toBeLessThanOrEqual(POR_USUARIO);
  expect(codigos.at(-1), 'la última, ya limitada').toBe(429);
});

test('ráfaga concurrente: los límites se respetan aunque las peticiones lleguen a la vez', async () => {
  test.setTimeout(330_000);
  const api = await contextoApi();
  const atendidos = (codigos: number[]) => codigos.filter((c) => c !== 429).length;

  await ventanaNueva();
  const victima = `bruto_${sufijo()}`;
  const contraCuenta = await Promise.all(Array.from({ length: 40 }, () => intento(api, victima)));

  await ventanaNueva();
  const rociado = await Promise.all(Array.from({ length: 60 }, () => intento(api, `rociado_${sufijo()}`)));

  await ventanaNueva();
  const s = await sesionApi('qa_contabilidad');
  const me = await Promise.all(Array.from({ length: 160 }, () => s.ctx.get('/api/v1/me').then((r) => r.status())));

  test.info().annotations.push({ type: 'ráfaga', description: `contra una cuenta ${atendidos(contraCuenta)}/40 (límite ${POR_CUENTA}); `
    + `rociado ${atendidos(rociado)}/60 (límite ${POR_IP}); /me ${atendidos(me)}/160 (límite ${POR_USUARIO})` });
  expect(atendidos(contraCuenta), 'intentos atendidos contra una cuenta').toBeLessThanOrEqual(POR_CUENTA);
  expect(atendidos(rociado), 'intentos atendidos desde la IP').toBeLessThanOrEqual(POR_IP);
  expect(atendidos(me), 'peticiones atendidas a un usuario').toBeLessThanOrEqual(POR_USUARIO);
  expect([...contraCuenta, ...rociado].every((c) => c === 400 || c === 429), 'solo 400 o 429 en el inicio de sesión').toBe(true);
  expect(me.every((c) => c === 200 || c === 429), 'solo 200 o 429 en la API').toBe(true);
});

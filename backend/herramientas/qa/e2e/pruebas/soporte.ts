/*
 * Soporte de las pruebas de la fase 7: usuarios sembrados, TOTP, Mailpit, sesión por
 * API y por la interfaz, y verificaciones directas en la base (dentro de la ventana, que se restaura al terminar).
 */
import { createHmac, randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { expect, type APIRequestContext, type Page, request as pwRequest } from '@playwright/test';
import oracledb from 'oracledb';

export interface UsuarioQa {
  id: string;
  rol: string;
  global: boolean;
  sedes: number[];
  password: string;
  correo: string;
  metodo_2fa: 'TOTP' | 'EMAIL' | null;
  secreto_totp: string | null;
  debe_cambiar: boolean;
}

const siembra = JSON.parse(readFileSync(process.env.QA_USUARIOS ?? '/qa/usuarios.json', 'utf8')) as {
  sedes: { A: number; B: number };
  usuarios: Record<string, UsuarioQa>;
};
export const SEDES = siembra.sedes;
export const URL_QA = process.env.QA_URL ?? 'https://e2e.inventario.local';
export const API = `${URL_QA}/api/v1`;
const MAILPIT = process.env.QA_MAILPIT ?? 'http://mailpit:8025';

export function usuario(nombre: string): UsuarioQa & { username: string } {
  const u = siembra.usuarios[nombre];
  if (!u) throw new Error(`Usuario no sembrado: ${nombre}`);
  return { ...u, username: nombre };
}

/** Sufijo único para datos creados por una prueba. */
export const sufijo = (): string => randomBytes(4).toString('hex');

// Las mismas secuencias que rechaza App\Seguridad\PoliticaContrasenas (cuatro caracteres seguidos).
const SECUENCIAS = ['0123456789', '9876543210', 'abcdefghijklmnopqrstuvwxyz', 'zyxwvutsrqponmlkjihgfedcba',
  'qwertyuiop', 'asdfghjkl', 'zxcvbnm', 'poiuytrewq', 'lkjhgfdsa', 'mnbvcxz'];

/** Clave aleatoria que cumple la política: un sufijo al azar nunca debe traer «1234» o «abcd» y volver intermitente una prueba. */
export function claveAleatoria(prefijo: string, final: string): string {
  for (;;) {
    const clave = `${prefijo}${sufijo()}${sufijo()}${final}`;
    const t = clave.toLowerCase();
    // También cuatro caracteres iguales seguidos (PoliticaContrasenas::tieneRepeticion): un sufijo al azar daba repeated_chars.
    let valida = !/(.)\1{3}/u.test(clave);
    for (let i = 0; valida && i + 4 <= t.length; i++) {
      if (SECUENCIAS.some((s) => s.includes(t.slice(i, i + 4)))) valida = false;
    }
    if (valida) return clave;
  }
}

// --- TOTP (RFC 6238, SHA-1, 30 s, 6 dígitos), igual que App\Seguridad\Totp ---
function base32(texto: string): Buffer {
  const alfabeto = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let bits = '';
  for (const c of texto.replace(/=+$/, '').toUpperCase()) {
    const v = alfabeto.indexOf(c);
    if (v < 0) throw new Error('Secreto TOTP inválido');
    bits += v.toString(2).padStart(5, '0');
  }
  const bytes: number[] = [];
  for (let i = 0; i + 8 <= bits.length; i += 8) bytes.push(parseInt(bits.slice(i, i + 8), 2));
  return Buffer.from(bytes);
}

export function totp(secreto: string, momento = Date.now(), desfase = 0): string {
  const paso = Math.floor(momento / 1000 / 30) + desfase;
  const contador = Buffer.alloc(8);
  contador.writeBigUInt64BE(BigInt(paso));
  const h = createHmac('sha1', base32(secreto)).update(contador).digest();
  const o = h[h.length - 1] & 0x0f;
  const n = (h.readUInt32BE(o) & 0x7fffffff) % 1_000_000;
  return n.toString().padStart(6, '0');
}

/**
 * El servidor rechaza reutilizar un paso TOTP ya usado (USU_2FA_Ultimo_Paso). Los workers de
 * Playwright son procesos distintos: cada paso se reserva creando un archivo de forma
 * exclusiva (`wx`); si otro ya lo tomó, se espera al paso siguiente.
 */
export async function totpNuevo(secreto: string, usuarioId?: string): Promise<string> {
  const huella = createHmac('sha1', 'qa').update(secreto).digest('hex').slice(0, 12);
  // Paso ya usado en corridas anteriores (otro contenedor): lo guarda el servidor.
  const usado = usuarioId
    ? Number((await consulta<any>('SELECT NVL("USU_2FA_Ultimo_Paso", -1) P FROM "INV_USUARIO" WHERE "USU_Usuario" = :u', { u: usuarioId }))[0]?.P ?? -1)
    : -1;
  for (;;) {
    const ahora = Date.now();
    const paso = Math.floor(ahora / 30000);
    // Con menos de 3 s de vida, el código podría caducar en tránsito: se espera al siguiente.
    if (ahora % 30000 < 27000 && paso > usado) {
      try {
        writeFileSync(`/tmp/totp-${huella}-${paso}`, '', { flag: 'wx' });
        return totp(secreto, ahora);
      } catch { /* paso ya usado por otro worker */ }
    }
    await new Promise((r) => setTimeout(r, 1000));
  }
}

/** Un inicio de sesión con 2FA dura a lo sumo dos pasos TOTP: un cerrojo más viejo quedó de una prueba que se cortó. */
const CERROJO_HUERFANO_MS = 90_000;

/**
 * Cerrojo entre workers (mkdir es atómico): un solo inicio de sesión con 2FA por usuario a la vez. Si la
 * prueba que lo tenía se cortó a mitad (tiempo agotado), el cerrojo caduca y no arrastra a las siguientes.
 */
export async function conCerrojo<T>(nombre: string, fn: () => Promise<T>, huerfanoMs = CERROJO_HUERFANO_MS): Promise<T> {
  const dir = `/tmp/cerrojo-${nombre}`;
  for (let i = 0; ; i++) {
    try { mkdirSync(dir); break; } catch {
      try {
        if (Date.now() - statSync(dir).mtimeMs > huerfanoMs) rmSync(dir, { recursive: true, force: true });
      } catch { /* lo liberó otro worker entre tanto */ }
      if (i > 600) throw new Error(`Cerrojo ${nombre} ocupado`);
      await new Promise((r) => setTimeout(r, 500));
    }
  }
  try { return await fn(); } finally { rmSync(dir, { recursive: true, force: true }); }
}

/**
 * La importación de Excel solo existe mientras ningún mes está cerrado (IMPORT_ONLY_BEFORE_FIRST_CLOSE, en todas las
 * sedes). La prueba que cierra y reabre un mes y las que importan se turnan con este cerrojo.
 */
// Margen de 5 minutos antes de darlo por huérfano: la prueba del Excel hostil (bomba zip) tarda hasta 3.
export const sinMesCerrado = <T>(fn: () => Promise<T>): Promise<T> => conCerrojo('cierre-mensual', fn, 300_000);

// --- Mailpit ---
interface MensajeMailpit { ID: string; Subject: string; Created: string; To: { Address: string }[] }

export async function correos(destino: string, desde?: Date): Promise<MensajeMailpit[]> {
  const r = await fetch(`${MAILPIT}/api/v1/search?query=${encodeURIComponent(`to:"${destino}"`)}&limit=50`);
  const datos = (await r.json()) as { messages: MensajeMailpit[] };
  return datos.messages.filter((m) => !desde || new Date(m.Created) >= desde);
}

export async function textoCorreo(id: string): Promise<{ texto: string; html: string; asunto: string; cabeceras: Record<string, string[]> }> {
  const m = (await (await fetch(`${MAILPIT}/api/v1/message/${id}`)).json()) as { Text: string; HTML: string; Subject: string };
  const cab = (await (await fetch(`${MAILPIT}/api/v1/message/${id}/headers`)).json()) as Record<string, string[]>;
  return { texto: m.Text, html: m.HTML, asunto: m.Subject, cabeceras: cab };
}

/** Espera un correo nuevo para `destino` y devuelve el primer código de 6 dígitos o el texto. */
export async function esperarCorreo(destino: string, desde: Date, patron: RegExp = /\b(\d{6})\b/): Promise<string> {
  for (let i = 0; i < 60; i++) {
    const lista = await correos(destino, desde);
    for (const m of lista) {
      const { texto, html } = await textoCorreo(m.ID);
      const encontrado = `${texto}
${html}`.match(patron);
      if (encontrado) return encontrado[1] ?? encontrado[0];
    }
    await new Promise((r) => setTimeout(r, 1000));
  }
  throw new Error(`No llegó a Mailpit un correo para ${destino}`);
}

// --- Sesión por API ---
export interface Sesion { token: string; ctx: APIRequestContext; usuario: UsuarioQa & { username: string } }

export async function contextoApi(): Promise<APIRequestContext> {
  return pwRequest.newContext({ baseURL: URL_QA, ignoreHTTPSErrors: true });
}

export async function sesionApi(nombre: string): Promise<Sesion> {
  const u = usuario(nombre);
  const ctx = await contextoApi();
  const token = await conCerrojo(nombre, async () => {
    const desde = new Date();
    const r = await ctx.post('/api/v1/login/access-token', { form: { username: u.username, password: u.password } });
    expect(r.status(), `login de ${nombre}`).toBe(200);
    let cuerpo = (await r.json()) as { access_token?: string; requires_2fa?: boolean; challenge_token?: string; method?: string };
    if (cuerpo.requires_2fa) {
      const code = cuerpo.method === 'TOTP' ? await totpNuevo(u.secreto_totp!, u.id) : await esperarCorreo(u.correo, desde);
      const v = await ctx.post('/api/v1/login/2fa/verify', { data: { challenge_token: cuerpo.challenge_token, code } });
      expect(v.status(), `2FA de ${nombre}`).toBe(200);
      cuerpo = await v.json();
    }
    return cuerpo.access_token!;
  });
  const conToken = await pwRequest.newContext({
    baseURL: URL_QA, ignoreHTTPSErrors: true, extraHTTPHeaders: { Authorization: `Bearer ${token}` },
  });
  return { token, ctx: conToken, usuario: u };
}

// --- Sesión por la interfaz ---
export async function iniciarSesionUi(page: Page, nombre: string): Promise<void> {
  const u = usuario(nombre);
  await page.goto('/login');
  await conCerrojo(nombre, async () => {
    const desde = new Date();
    await page.getByLabel('Usuario', { exact: true }).fill(u.username);
    await page.getByLabel('Contraseña', { exact: true }).fill(u.password);
    await page.getByRole('button', { name: 'Iniciar sesión' }).click();
    if (u.metodo_2fa) {
      const campo = page.getByLabel('Código de verificación');
      await expect(campo).toBeVisible();
      const code = u.metodo_2fa === 'TOTP' ? await totpNuevo(u.secreto_totp!, u.id) : await esperarCorreo(u.correo, desde);
      await campo.fill(code);
      await campo.press('Enter');
    }
    await expect(page).not.toHaveURL(/\/login/);
    // Termina la navegación posterior al login (WebKit interrumpe un goto inmediato).
    await page.waitForLoadState('networkidle');
    // La pantalla de inicio redirige según el rol cuando ya lo conoce (SUPER_ADMIN a /usuarios):
    // se espera a que la dirección quede quieta medio segundo antes de seguir.
    let previa = page.url();
    await expect.poll(async () => {
      await page.waitForTimeout(500);
      const estable = page.url() === previa;
      previa = page.url();
      return estable;
    }, { timeout: 10_000 }).toBe(true);
  });
}

// --- Oracle (verificaciones; la ventana se restaura al terminar) ---
oracledb.fetchAsString = [oracledb.CLOB];
/** Conexión directa; con `usuarioCtx` fija el contexto VPD como lo hace la API (INV_CTX.fijar_usuario). */
async function conexion(como: 'dueno' | 'app', usuarioCtx?: string): Promise<oracledb.Connection> {
  const cx = await oracledb.getConnection({
    user: como === 'dueno' ? process.env.QA_ORACLE_DUENO || 'INVENTARIO' : process.env.QA_ORACLE_APP || 'INVENTARIO_APP',
    password: como === 'dueno' ? process.env.QA_ORACLE_DUENO_CLAVE : process.env.QA_ORACLE_APP_CLAVE,
    connectString: process.env.QA_ORACLE ?? 'oracle:1521/XEPDB1',
  });
  if (como === 'app') await cx.execute('ALTER SESSION SET CURRENT_SCHEMA = "INVENTARIO"');
  if (usuarioCtx) await cx.execute('BEGIN INV_CTX.fijar_usuario(:u); END;', { u: usuarioCtx });
  return cx;
}

export async function consulta<T = Record<string, unknown>>(sql: string, binds: Record<string, unknown> | unknown[] = [],
  como: 'dueno' | 'app' = 'dueno', usuarioCtx?: string): Promise<T[]> {
  const cx = await conexion(como, usuarioCtx);
  try {
    const r = await cx.execute<T>(sql, binds as oracledb.BindParameters, { outFormat: oracledb.OUT_FORMAT_OBJECT });
    return (r.rows ?? []) as T[];
  } finally {
    await cx.close();
  }
}

export async function ejecutar(sql: string, binds: Record<string, unknown> | unknown[] = [], como: 'dueno' | 'app' = 'dueno',
  usuarioCtx?: string): Promise<number> {
  const cx = await conexion(como, usuarioCtx);
  try {
    const r = await cx.execute(sql, binds as oracledb.BindParameters, { autoCommit: true });
    return r.rowsAffected ?? 0;
  } finally {
    await cx.close();
  }
}

/**
 * Navega; si una redirección de la aplicación tras el inicio de sesión corta la navegación
 * (Firefox: NS_BINDING_ABORTED; WebKit: «interrupted by another navigation»), espera y reintenta una vez.
 */
export async function irA(page: Page, url: string): Promise<void> {
  // Justo después de entrar, la app redirige a /inicio y Firefox corta la navegación en curso
  // (interrupted, NS_BINDING_ABORTED, NS_ERROR_FAILURE o, si la redirección llega mientras carga, «<unknown error>»):
  // se espera a que se asiente y se repite. Quien llama verifica después dónde terminó.
  for (let intento = 1; ; intento++) {
    try {
      await page.goto(url);
      return;
    } catch (err) {
      if (intento >= 3 || !/interrupted|NS_BINDING_ABORTED|NS_ERROR_FAILURE|aborted|<unknown error>/i.test(String(err))) throw err;
      await page.waitForLoadState('networkidle').catch(() => undefined);
      await page.waitForTimeout(500);
    }
  }
}

/**
 * Recarga con el mismo criterio que `irA`: una navegación cortada por la aplicación se espera y se repite.
 * Firefox puede cortar también la segunda (la SPA redirige tras renovar la sesión): hasta tres intentos.
 */
export async function recargar(page: Page): Promise<void> {
  for (let intento = 1; ; intento++) {
    try {
      await page.reload();
      return;
    } catch (err) {
      if (intento >= 3 || !/interrupted|NS_BINDING_ABORTED|aborted/i.test(String(err))) throw err;
      await page.waitForLoadState('networkidle').catch(() => undefined);
      await page.waitForTimeout(500);
    }
  }
}

/** Llena la orden de compra con el ejemplo del campo, que ya trae el país de la sede y el año. */
export async function llenarOrdenDeCompra(pagina: Page) {
  const campo = pagina.getByLabel('Orden de compra');
  await campo.fill((await campo.getAttribute('placeholder')) ?? '');
}

/**
 * Cierra una toma física como la pantalla: una toma grande responde 202 «CERRANDO» y el worker la termina (una pasada por
 * minuto); se consulta hasta que queda CERRADA y se devuelve con su resumen.
 */
export async function cerrarToma(ctx: APIRequestContext, toma: number | string, datos: Record<string, unknown> = {}): Promise<any> {
  const r = await ctx.post(`/api/v1/inventario/tomas/${toma}/cerrar`, { data: datos });
  expect([200, 202], await r.text()).toContain(r.status());
  let t = await r.json();
  const hasta = Date.now() + 180_000;
  while ('CERRANDO' === t.TOM_Estado && Date.now() < hasta) {
    await new Promise((listo) => setTimeout(listo, 3_000));
    t = await (await ctx.get(`/api/v1/inventario/tomas/${toma}`)).json();
  }
  return t;
}

/** En un teléfono el menú lateral está cerrado: se abre antes de buscar algo en él. En escritorio no hace nada. */
export async function abrirMenu(page: Page): Promise<void> {
  const expandir = page.getByRole('button', { name: 'Expandir menú' }).filter({ visible: true });
  const cuenta = page.locator('[aria-haspopup="menu"]').filter({ hasText: /Administrador|Compras|Técnico/ }).filter({ visible: true });
  await expect(expandir.or(cuenta).first()).toBeVisible();
  if (await expandir.count()) await expandir.first().click();
}

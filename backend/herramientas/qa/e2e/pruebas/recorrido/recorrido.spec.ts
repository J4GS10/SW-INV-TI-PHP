/*
 * RECORRIDO COMPLETO del cliente sobre la base de producción (dentro de la ventana de e2e.sh, que restaura al
 * terminar). Encadena lo que el cliente hará de verdad, con cuentas NUEVAS creadas desde la pantalla de
 * Usuarios y accesos y una contraseña de prueba que cumple la política (CLAVE):
 *
 *   1. el administrador del sistema crea las cuentas en la interfaz (una por rol, con su alcance)
 *   2. primer ingreso de cada cuenta: cambio de la temporal a la clave definitiva y MFA enrolado desde el QR
 *   3. cada rol ve solo lo que trabaja (caja negra por la API: lo ajeno responde 403)
 *   4. catálogo por la API, ingreso a bodega por la interfaz (Compras → el técnico clasifica y completa la serie)
 *   5. entrega de puesto por la interfaz, transferencia, mantenimiento, devolución y baja con aprobación
 *   6. consumible con mínimo, salida que lo cruza y aviso en la campana del técnico
 *   7. toma física, hoja de vida, cierre mensual y exportes
 *   y en cada paso, validaciones de lógica: entradas inválidas y reglas de negocio responden 4xx, nunca 5xx.
 *
 * Lo esencial del flujo se exige (expect); lo que es de usabilidad (un botón que debería quedar apagado, un
 * aviso) se anota como fallo suave (expect.soft) para que el recorrido siga y el informe lo liste todo.
 */
import { test, expect, type Page, type APIRequestContext, type Browser, request as pwRequest } from '@playwright/test';
import { SEDES, URL_QA, claveAleatoria, conCerrojo, consulta, ejecutar, iniciarSesionUi, irA, llenarOrdenDeCompra, sesionApi, sufijo, totpNuevo, cerrarToma } from '../soporte';
import { area, hex, kardexDe, persona, uuid } from '../datos';
import { leerQr } from '../qr';

test.describe.configure({ mode: 'serial' });

// La clave definitiva de las cuentas del recorrido: aleatoria por corrida y que cumple la política (nunca
// una clave real en el repositorio; RECORRIDO_CLAVE la fija si hace falta repetir con una conocida).
const CLAVE = process.env.RECORRIDO_CLAVE || claveAleatoria('Rec', 'Q7');
const s = sufijo();
/** Los nombres de persona solo admiten letras: el sufijo se pasa a letras. */
const letras = (t: string): string => t.replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);

interface Cuenta {
  username: string;
  rol: string;
  rolEtiqueta: string;
  nombre: string;
  apellido: string;
  persona?: string;
  id?: string;
  secreto?: string;
  temporal: string;
}

const cuenta = (clave: string, rol: string, rolEtiqueta: string, nombre: string): Cuenta =>
  ({ username: `rt_${clave}_${s}`, rol, rolEtiqueta, nombre, apellido: `Recorrido${letras(s)}${clave.replace(/\d/g, '')}`, temporal: '' });

const cuentas = {
  admin1: cuenta('admin1', 'ADMIN_TI', 'Administrador de TI', 'Andrea'),
  admin2: cuenta('admin2', 'ADMIN_TI', 'Administrador de TI', 'Bruno'),
  tecnico: cuenta('tecnico', 'TECNICO', 'Técnico', 'Carla'),
  compras: cuenta('compras', 'COMPRAS', 'Compras y Contabilidad', 'Diego'),
  auditor: cuenta('auditor', 'AUDITOR', 'Auditor', 'Elena'),
  consulta: cuenta('consulta', 'CONSULTA', 'Solo consulta', 'Fabio'),
};
type Clave = keyof typeof cuentas;
const POR_SEDE: Clave[] = ['tecnico', 'compras', 'consulta'];

const api = {} as Record<Clave, APIRequestContext>;

// Estado compartido entre los pasos del recorrido.
const r: {
  tipo?: number; modelo?: number; tipoNombre?: string; modeloNombre?: string; proveedor?: string; producto?: string;
  laptop?: { id: string; codigo: string }; receptor?: { id: string; nombre: string }; otraPersona?: string;
  areaA?: number; areaANombre?: string; areaB?: number;
} = {};

/**
 * Las cuentas rt_* son nuevas y ven las guías de cada pantalla (las qa_* las tienen apagadas): si una
 * se abre antes de empezar, se cierra con «Omitir», como lo haría la persona.
 */
const nuevaPagina = async (browser: Browser): Promise<Page> => {
  const page = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  const omitir = page.getByRole('dialog').getByRole('button', { name: 'Omitir', exact: true });
  await page.addLocatorHandler(omitir, async () => { await omitir.click(); });
  return page;
};

/** Inicio de sesión por la API con la contraseña de prueba y el TOTP enrolado en el primer ingreso. */
async function sesion(c: Cuenta): Promise<APIRequestContext> {
  const ctx = await pwRequest.newContext({ baseURL: URL_QA, ignoreHTTPSErrors: true });
  const login = await ctx.post('/api/v1/login/access-token', { form: { username: c.username, password: CLAVE } });
  expect(login.status(), `login de ${c.username}: ${await login.text()}`).toBe(200);
  let cuerpo = await login.json();
  if (cuerpo.requires_2fa) {
    expect(cuerpo.method, `${c.username} enroló TOTP`).toBe('TOTP');
    const v = await ctx.post('/api/v1/login/2fa/verify', { data: { challenge_token: cuerpo.challenge_token, code: await totpNuevo(c.secreto!, c.id) } });
    expect(v.status(), `2FA de ${c.username}`).toBe(200);
    cuerpo = await v.json();
  }
  await ctx.dispose();
  return pwRequest.newContext({ baseURL: URL_QA, ignoreHTTPSErrors: true, extraHTTPHeaders: { Authorization: `Bearer ${cuerpo.access_token}` } });
}

/** Entra en la interfaz con la clave definitiva y el TOTP enrolado. */
async function entrarConClave(page: Page, c: Cuenta): Promise<void> {
  await page.goto('/login');
  await page.getByLabel('Usuario', { exact: true }).fill(c.username);
  await page.getByLabel('Contraseña', { exact: true }).fill(CLAVE);
  await page.getByRole('button', { name: 'Iniciar sesión' }).click();
  const campo = page.getByLabel('Código de verificación');
  await expect(campo.or(page.getByRole('button', { name: /Expandir menú|Contraer menú/ })).first()).toBeVisible();
  if (await campo.isVisible()) {
    await campo.fill(await totpNuevo(c.secreto!, c.id));
    await campo.press('Enter');
  }
  await expect(page).not.toHaveURL(/\/login/);
  await page.waitForLoadState('networkidle');
}

type Respuesta = { status(): number; text(): Promise<string> };
const detalleDe = (texto: string): string => { try { return String(JSON.parse(texto).detail ?? ''); } catch { return ''; } };

/** Regla de negocio o entrada mala: 4xx con código traducible, nunca 5xx. */
async function rechazo(res: Respuesta, esperado?: number): Promise<string> {
  const texto = await res.text();
  expect(res.status(), texto).toBeLessThan(500);
  if (esperado) expect(res.status(), texto).toBe(esperado);
  else expect(res.status(), texto).toBeGreaterThanOrEqual(400);
  return detalleDe(texto);
}

/** Lo mismo, como fallo suave: se anota y el recorrido sigue. Un 5xx sí corta. */
async function rechazoSuave(nombre: string, res: Respuesta): Promise<void> {
  const texto = await res.text();
  expect(res.status(), `${nombre}: ${texto}`).toBeLessThan(500);
  expect.soft(res.status(), `${nombre} debería rechazarse: ${texto.slice(0, 200)}`).toBeGreaterThanOrEqual(400);
}

const tiposKardex = async (activo: string): Promise<string[]> =>
  (await kardexDe(activo)).map((k) => k.KDX_TIPO).filter((t) => t !== 'INVENTARIO_FISICO');

const estadoEnBd = async (activo: string): Promise<string> => (await consulta<any>('SELECT e."EOP_Nombre" N FROM "INV_ACTIVO" a '
  + 'JOIN "INV_ESTADO_OPERATIVO" e ON e."EOP_Estado_Operativo" = a."EOP_Estado_Operativo" WHERE a."ACT_Activo" = :a', { a: hex(activo) }))[0].N;

// ---------------------------------------------------------------------------------------------------------------
test('1. el administrador del sistema crea una cuenta por rol desde Usuarios y accesos', async ({ page }) => {
  test.setTimeout(600_000);
  // Las personas existen antes (las carga RR. HH. o el AD): la cuenta se cuelga de una persona.
  const dep = (await consulta<{ V: number }>('SELECT MIN("DEP_Departamento") V FROM "INV_DEPARTAMENTO" WHERE "DEP_Activo" = 1'))[0].V;
  const car = (await consulta<{ V: number }>('SELECT MIN("CAR_Cargo") V FROM "INV_CARGO"'))[0].V;
  for (const c of Object.values(cuentas)) {
    const id = (await consulta<{ V: string }>('SELECT LOWER(RAWTOHEX(SYS_GUID())) V FROM DUAL'))[0].V;
    await ejecutar('INSERT INTO "INV_PERSONA" ("PER_Persona", "PER_Primer_Nombre", "PER_Primer_Apellido", "PER_Email_Corporativo", '
      + '"PER_Estado", "DEP_Departamento", "CAR_Cargo", "SED_Sede") VALUES (:id, :n, :a, :c, 1, :d, :k, :s)',
    { id, n: c.nombre, a: c.apellido, c: `${c.username.replace(/_/g, '.')}@recorrido.local`, d: dep, k: car, s: SEDES.A });
    c.persona = uuid(id);
    c.temporal = claveAleatoria('Tmp.', 'Xq7');
  }

  await iniciarSesionUi(page, 'qa_superadmin');
  await irA(page, '/usuarios');
  let avisos = 0;
  for (const [clave, c] of Object.entries(cuentas) as [Clave, Cuenta][]) {
    await page.getByRole('button', { name: 'Nuevo usuario' }).click();
    const d = page.getByRole('dialog', { name: 'Crear usuario' });
    await expect(d).toBeVisible();
    // Vacío no se guarda (validación en el cliente): el diálogo sigue abierto y no sale ninguna petición.
    await d.getByRole('button', { name: 'Guardar' }).click();
    await expect(d).toBeVisible();

    await d.getByRole('combobox', { name: /^Empleado/ }).fill(c.apellido);
    // admin1 y admin2 comparten apellido: se elige por nombre y apellido.
    await page.getByRole('option').filter({ hasText: `${c.nombre} ${c.apellido}` }).first().click();
    await d.getByRole('textbox', { name: /^Usuario/ }).fill(c.username);
    await d.getByRole('combobox', { name: /^Rol/ }).click();
    await page.getByRole('option', { name: c.rolEtiqueta, exact: true }).click();
    if (c.rol === 'ADMIN_TI') {
      await expect.soft(d.getByText('Este rol exige verificación en dos pasos', { exact: false })).toBeVisible();
      const global = d.getByLabel('Todas las sedes (alcance global)');
      if (!(await global.isChecked())) await global.check();
    } else if (POR_SEDE.includes(clave)) {
      const global = d.getByLabel('Todas las sedes (alcance global)');
      if ((await global.count()) && (await global.isChecked())) await global.uncheck();
      // La sede de la persona llega sugerida (mínimo privilegio); solo se elige si no vino.
      const sugerida = d.getByRole('button', { name: /^QA Sede Norte/ });
      if (!(await sugerida.count())) {
        await d.getByRole('combobox', { name: /^Sedes/ }).click();
        await page.getByRole('option', { name: /QA Sede Norte/ }).click();
        // Escape solo si la lista sigue abierta: con ella cerrada iría al diálogo («¿Descartar lo escrito?»).
        if (await page.getByRole('listbox').isVisible().catch(() => false)) await page.keyboard.press('Escape');
      }
      await expect(sugerida).toBeVisible();
    }
    // Una temporal que no cumple la política no se acepta.
    const temporal = d.getByLabel('Contraseña temporal', { exact: false }).first();
    await temporal.fill('corta');
    await d.getByRole('button', { name: 'Guardar' }).click();
    await expect(d).toBeVisible();
    await temporal.fill(c.temporal);
    const creada = page.waitForResponse((x) => /\/api\/v1\/org\/usuarios\/?$/.test(x.url()) && x.request().method() === 'POST');
    await d.getByRole('button', { name: 'Guardar' }).click();
    const res = await creada;
    expect(res.status(), `${c.username}: ${await res.text()}`).toBe(201);
    await expect(d).toHaveCount(0);
    // El aviso sale con la primera cuenta; las siguientes repiten el mismo texto y la app no apila duplicados
    // (preventDuplicate), así que de ahí en adelante lo que cuenta es el diálogo cerrado y lo que quedó en Oracle.
    if (avisos++ === 0) await expect(page.getByText('Usuario creado correctamente').first()).toBeVisible();
  }

  // Lo creado en la interfaz es lo que quedó en Oracle: persona, rol, alcance y cambio obligatorio.
  for (const [clave, c] of Object.entries(cuentas) as [Clave, Cuenta][]) {
    const [u] = await consulta<any>('SELECT "USU_Usuario" ID, "USU_Rol" ROL, "USU_Alcance_Global" G, "USU_Debe_Cambiar_Password" DC, "PER_Persona" P '
      + 'FROM "INV_USUARIO" WHERE "USU_Username" = :u', { u: c.username });
    expect(u, `cuenta ${c.username} en la base`).toBeTruthy();
    expect([u.ROL, String(u.P).toLowerCase(), Number(u.DC)]).toEqual([c.rol, hex(c.persona!), 1]);
    c.id = String(u.ID);
    if (c.rol === 'ADMIN_TI') expect(Number(u.G)).toBe(1);
    if (POR_SEDE.includes(clave)) {
      expect(Number(u.G)).toBe(0);
      const sedes = await consulta<any>('SELECT "SED_Sede" S FROM "INV_USUARIO_SEDE" WHERE "USU_Usuario" = :u', { u: c.id });
      expect(sedes.map((x) => Number(x.S))).toEqual([SEDES.A]);
    }
  }

  // Una persona que ya tiene cuenta se avisa al elegirla.
  await page.getByRole('button', { name: 'Nuevo usuario' }).click();
  const d = page.getByRole('dialog', { name: 'Crear usuario' });
  await d.getByRole('combobox', { name: /^Empleado/ }).fill(cuentas.admin1.apellido);
  const opcion = page.getByRole('option').filter({ hasText: cuentas.admin1.apellido });
  if (await opcion.count()) {
    await opcion.first().click();
    await expect.soft(d.getByText(`Esta persona ya tiene el usuario ${cuentas.admin1.username}`)).toBeVisible();
  }
  await d.getByRole('button', { name: 'Cancelar' }).click();
});

// ---------------------------------------------------------------------------------------------------------------
test('1b. el empleado aún no está registrado: se crea desde «Nuevo usuario» y queda elegido', async ({ page }) => {
  test.setTimeout(300_000);
  // Solo letras: el apellido no admite números (la validación lo rechaza, como debe).
  const apellido = `Faltante${Date.now().toString(36).replace(/\d/g, (n) => 'abcdefghij'[Number(n)])}`;
  await iniciarSesionUi(page, 'qa_superadmin');
  await irA(page, '/usuarios');
  await page.getByRole('button', { name: 'Nuevo usuario' }).click();
  const d = page.getByRole('dialog', { name: 'Crear usuario' });
  await d.getByRole('combobox', { name: /^Empleado/ }).fill(`Nueva ${apellido}`);
  // Sin coincidencias, el selector ofrece crearla con lo escrito.
  await page.getByRole('button', { name: `Crear persona «Nueva ${apellido}»` }).click();
  const p = page.getByRole('dialog', { name: 'Nuevo empleado' });
  await expect(p).toBeVisible();
  await expect.soft(p.getByLabel('Primer apellido', { exact: false })).toHaveValue(apellido);
  const correo = p.getByLabel('Correo corporativo', { exact: false });
  if (!(await correo.inputValue())) await correo.fill(`nueva.${apellido.toLowerCase()}@recorrido.local`);
  for (const campo of ['Departamento', 'Cargo']) {
    await p.getByRole('combobox', { name: new RegExp(`^${campo}`) }).click();
    await page.getByRole('option').first().click();
  }
  const sede = p.getByRole('combobox', { name: /^Sede/ });
  if (await sede.count()) {
    await sede.click();
    await page.getByRole('option', { name: /QA Sede Norte/ }).click();
  }
  const creada = page.waitForResponse((x) => /\/api\/v1\/org\/personas\/?$/.test(x.url()) && x.request().method() === 'POST');
  await p.getByRole('button', { name: 'Guardar' }).click();
  const res = await creada;
  expect(res.status(), `alta de persona por SUPER_ADMIN: ${await res.text()}`).toBe(201);
  const persona = await res.json();
  await expect(p).toHaveCount(0);
  // Vuelve al formulario de usuario con la persona elegida.
  await expect(d.getByRole('combobox', { name: /^Empleado/ })).toHaveValue(new RegExp(apellido));
  const [fila] = await consulta<any>('SELECT "PER_Primer_Apellido" A, "SED_Sede" S FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(persona.PER_Persona) });
  expect([fila.A, Number(fila.S)]).toEqual([apellido, SEDES.A]);
  await d.getByRole('button', { name: 'Cancelar' }).click();
  // Con datos escritos puede pedir confirmación antes de descartar.
  const descartar = page.getByRole('button', { name: /Descartar/ });
  if (await descartar.isVisible().catch(() => false)) await descartar.click();
});

// ---------------------------------------------------------------------------------------------------------------
test('2. primer ingreso de cada cuenta: cambia la temporal por la clave definitiva y enrola el MFA desde el QR', async ({ browser }) => {
  test.setTimeout(900_000);
  for (const [clave, c] of Object.entries(cuentas) as [Clave, Cuenta][]) {
    const page = await nuevaPagina(browser);
    await page.goto('/login');
    await page.getByLabel('Usuario', { exact: true }).fill(c.username);
    await page.getByLabel('Contraseña', { exact: true }).fill(c.temporal);
    await page.getByRole('button', { name: 'Iniciar sesión' }).click();

    await expect(page.getByText('Cambie su contraseña temporal')).toBeVisible();
    // Mejora 15: si después viene el segundo factor, la pantalla anuncia «Paso 1 de 3».
    const paso1 = await page.getByText('Paso 1 de 3').isVisible();
    const cambiar = page.getByRole('button', { name: 'Cambiar y continuar' });
    await page.getByLabel('Contraseña temporal').fill(c.temporal);
    // La nueva igual a la temporal: el formulario no deja continuar.
    await page.getByLabel('Nueva contraseña', { exact: true }).fill(c.temporal);
    await page.getByLabel('Confirmar nueva contraseña').fill(c.temporal);
    await expect.soft(cambiar, 'nueva igual a la temporal').toBeDisabled();
    // La confirmación distinta: tampoco.
    await page.getByLabel('Nueva contraseña', { exact: true }).fill(CLAVE);
    await page.getByLabel('Confirmar nueva contraseña').fill(`${CLAVE}x`);
    await expect.soft(cambiar, 'confirmación distinta').toBeDisabled();
    await page.getByLabel('Confirmar nueva contraseña').fill(CLAVE);
    await cambiar.click();
    await expect(page.getByText('Cambie su contraseña temporal')).toHaveCount(0, { timeout: 30_000 });

    // MFA obligatorio (la suite lo enciende para todos, como lo haría el administrador): se enrola con el QR.
    const enrolar = page.getByText('Configure la verificación en dos pasos');
    const menu = page.getByRole('button', { name: /Expandir menú|Contraer menú/ });
    await expect(enrolar.or(menu).first()).toBeVisible({ timeout: 30_000 });
    if (await enrolar.isVisible()) {
      expect.soft(paso1, `${c.rol}: el cambio de clave anunciaba los 3 pasos`).toBe(true);
      await expect.soft(page.getByText('Paso 2 de 3')).toBeVisible();
      await page.getByText('App de autenticación').click();
      const qr = page.getByRole('img', { name: 'Código QR para configurar la verificación en dos pasos' });
      await expect(qr).toBeVisible();
      const [texto] = await leerQr(await qr.screenshot({ scale: 'device' }));
      const uri = new URL(texto);
      expect(uri.protocol).toBe('otpauth:');
      c.secreto = uri.searchParams.get('secret')!;
      // Un código equivocado no activa nada.
      await page.getByLabel('Código de 6 dígitos').fill('000000');
      await page.getByRole('button', { name: 'Activar' }).click();
      await page.waitForTimeout(1_000);
      await expect(page.getByText('Códigos de recuperación')).toHaveCount(0);
      await page.getByLabel('Código de 6 dígitos').fill(await totpNuevo(c.secreto, c.id));
      await page.getByRole('button', { name: 'Activar' }).click();
      await expect(page.getByText('Códigos de recuperación')).toBeVisible();
      await expect.soft(page.getByText('Paso 3 de 3')).toBeVisible();
      // En el alta obligatoria el botón final es «Entrar al sistema» (en Mi cuenta, «Cerrar»).
      const continuar = page.getByRole('button', { name: /^(Entrar al sistema|Continuar)$/ });
      await expect.soft(continuar, 'Continuar sin confirmar que guardó los códigos').toBeDisabled();
      await page.getByLabel('Guardé estos códigos en un lugar seguro').check();
      await continuar.click();
    } else {
      expect.soft(paso1, `${c.rol}: sin segundo factor no hay 3 pasos`).toBe(false);
    }
    await expect(menu).toBeVisible({ timeout: 30_000 });
    test.info().annotations.push({ type: `inicio de ${c.rol}`, description: new URL(page.url()).pathname });
    await page.context().close();

    // La temporal ya no sirve, una clave parecida tampoco, y la nueva sí.
    const anon = await pwRequest.newContext({ baseURL: URL_QA, ignoreHTTPSErrors: true });
    expect((await anon.post('/api/v1/login/access-token', { form: { username: c.username, password: c.temporal } })).status()).toBe(400);
    expect((await anon.post('/api/v1/login/access-token', { form: { username: c.username, password: `${CLAVE.slice(0, -1)}x` } })).status()).toBe(400);
    await anon.dispose();
    api[clave] = await sesion(c);
  }
  const pendientes = await consulta<any>('SELECT "USU_Username" U FROM "INV_USUARIO" WHERE "USU_Username" IN (:a, :b, :c, :d, :e, :f) AND "USU_Debe_Cambiar_Password" = 1',
    Object.values(cuentas).map((c) => c.username));
  expect(pendientes).toEqual([]);
});

// ---------------------------------------------------------------------------------------------------------------
test('3. cada rol ve solo lo que trabaja: lo ajeno responde 403 por la API', async () => {
  const raiz = (await sesionApi('qa_superadmin')).ctx;
  // Cuentas y accesos: solo quien administra el sistema.
  for (const clave of ['tecnico', 'compras', 'consulta', 'admin1'] as Clave[]) {
    expect((await api[clave].get('/api/v1/org/usuarios')).status(), `${clave} en /org/usuarios`).toBe(403);
  }
  expect((await raiz.get('/api/v1/org/usuarios')).status()).toBe(200);
  // El administrador del sistema no trabaja el inventario.
  const activosRaiz = await raiz.get('/api/v1/core/activos?limit=5');
  test.info().annotations.push({ type: 'SUPER_ADMIN en /core/activos', description: String(activosRaiz.status()) });
  if (activosRaiz.status() === 200) {
    const cuerpo = await activosRaiz.json();
    expect((Array.isArray(cuerpo) ? cuerpo : cuerpo.items ?? []).length, 'SUPER_ADMIN sin datos del inventario').toBe(0);
  } else {
    expect(activosRaiz.status()).toBe(403);
  }
  // Auditor y Solo consulta leen, no escriben.
  for (const clave of ['auditor', 'consulta'] as Clave[]) {
    expect((await api[clave].post('/api/v1/core/activos', { data: { ACT_Serie_Fabricante: `RT-${sufijo()}`, ACT_Costo: 1, SED_Sede: SEDES.A } })).status(),
      `${clave} no da de alta`).toBe(403);
  }
  expect((await api.auditor.get('/api/v1/gov/auditoria/resumen')).status()).toBe(200);
  expect((await api.tecnico.get('/api/v1/gov/auditoria')).status()).toBe(403);
  // La configuración del sistema no la cambia TI ni el técnico.
  for (const clave of ['admin1', 'tecnico'] as Clave[]) {
    expect((await api[clave].put('/api/v1/gov/config', { data: { SYS_Nombre_Empresa: 'x' } })).status(), `${clave} en /gov/config`).toBe(403);
  }
});

// ---------------------------------------------------------------------------------------------------------------
test('4. catálogo e ingreso a bodega: Compras registra, el técnico clasifica, confirma y completa la serie', async ({ browser }) => {
  test.setTimeout(420_000);
  const admin = api.admin1;
  r.tipoNombre = `Laptop RT ${s}`;
  const tipo = await admin.post('/api/v1/cat/tipos-activo', {
    data: { TAC_Nombre: r.tipoNombre, TAC_Prefijo: `RT${letras(s).slice(0, 3).toUpperCase()}`, TAC_Clase: 'COMPUTO', TAC_Aplica_Depreciacion: true } });
  expect(tipo.status(), await tipo.text()).toBe(201);
  r.tipo = (await tipo.json()).TAC_Tipo_Activo;
  await rechazoSuave('tipo de activo con nombre repetido', await admin.post('/api/v1/cat/tipos-activo', { data: { TAC_Nombre: r.tipoNombre, TAC_Clase: 'COMPUTO' } }));
  await rechazo(await admin.post('/api/v1/cat/marcas', { data: { MAR_Nombre: 'x' } }), 422);
  const marca = await admin.post('/api/v1/cat/marcas', { data: { MAR_Nombre: `Marca RT ${s}` } });
  expect(marca.status(), await marca.text()).toBe(201);
  const marcaId = (await marca.json()).MAR_Marca;
  r.modeloNombre = `Modelo RT ${s}`;
  const modelo = await admin.post('/api/v1/cat/modelos', { data: { MOD_Nombre: r.modeloNombre, MAR_Marca: marcaId, TAC_Tipo_Activo: r.tipo } });
  expect(modelo.status(), await modelo.text()).toBe(201);
  r.modelo = (await modelo.json()).MOD_Modelo;
  await rechazo(await admin.post('/api/v1/cat/modelos', { data: { MOD_Nombre: `Fantasma ${s}`, MAR_Marca: 999999999 } }));
  // Compras no administra el catálogo técnico.
  expect((await api.compras.post('/api/v1/cat/marcas', { data: { MAR_Nombre: `Marca ajena ${s}` } })).status()).toBe(403);
  r.proveedor = `Proveedor RT ${s}`;
  expect((await admin.post('/api/v1/compras/proveedores', { data: { PRV_Nombre: r.proveedor } })).status()).toBe(201);

  // --- Compras, en la interfaz ---
  r.producto = `Laptop recorrido ${s}`;
  const compras = await nuevaPagina(browser);
  await entrarConClave(compras, cuentas.compras);
  await compras.getByRole('link', { name: /Nuevo ingreso/ }).click();
  const guardar = compras.getByRole('button', { name: 'Registrar ingreso' });
  await expect(guardar).toBeDisabled();
  await compras.getByRole('combobox', { name: 'Proveedor' }).fill(r.proveedor);
  await compras.getByRole('option', { name: r.proveedor }).click();
  await compras.getByLabel('Factura o envío').fill(`F-RT-${s}`);
  await llenarOrdenDeCompra(compras);
  await compras.getByRole('textbox', { name: 'Producto' }).fill(r.producto);
  await compras.getByRole('textbox', { name: 'Cantidad' }).fill('1');
  await compras.getByRole('textbox', { name: 'Costo unitario' }).fill('-5');
  await expect.soft(guardar, 'costo negativo').toBeDisabled();
  await compras.getByRole('textbox', { name: 'Costo unitario' }).fill('8500.00');
  await compras.getByRole('textbox', { name: 'Cantidad' }).fill('0');
  await expect.soft(guardar, 'cantidad cero').toBeDisabled();
  await compras.getByRole('textbox', { name: 'Cantidad' }).fill('1');
  await expect(guardar).toBeEnabled();
  await guardar.click();
  await expect(compras).toHaveURL(/\/ingresos\/\d+$/);
  await expect(compras.getByText('TI debe confirmar lo recibido')).toBeVisible();
  const ruta = new URL(compras.url()).pathname;

  // --- Técnico, en la interfaz ---
  const tec = await nuevaPagina(browser);
  await entrarConClave(tec, cuentas.tecnico);
  await tec.goto(ruta);
  await expect(tec.getByText(r.producto)).toBeVisible();
  await expect(tec.getByText('8500.00')).toHaveCount(0); // el técnico no ve costos
  await tec.getByLabel('Clasificar como').click();
  await tec.getByRole('option', { name: 'Activo' }).click();
  await tec.getByLabel('Tipo de activo').fill(r.tipoNombre);
  await tec.getByRole('option', { name: r.tipoNombre }).click();
  await tec.getByLabel('Modelo', { exact: true }).click();
  await tec.getByRole('option', { name: new RegExp(r.modeloNombre) }).first().click();
  await tec.getByRole('button', { name: 'Confirmar lo recibido' }).click();
  await expect(tec.getByText('Ya entró al inventario')).toBeVisible();
  await tec.getByRole('link', { name: 'Por completar' }).first().click();
  const unidad = tec.locator('.MuiCard-root').filter({ hasText: r.producto });
  await expect(unidad).toHaveCount(1);
  // La serie se guarda en mayúsculas, sin importar cómo se escriba.
  const serie = `SN-RT-${s}`.toUpperCase();
  // Sin los datos obligatorios del tipo, Guardar no se habilita y la tarjeta dice qué falta.
  await expect.soft(unidad.getByText(/^Para guardar, complete: Serie, Procesador, RAM, Almacenamiento\./)).toBeVisible();
  // Nombre accesible (sin el «*» oculto de obligatorio): getByLabel exacto no lo encuentra.
  // El procesador se elige del catálogo técnico (todos los equipos con el mismo chip dicen lo mismo); si no está,
  // el técnico lo agrega ahí mismo, como haría en el trabajo.
  const cpu = unidad.getByRole('combobox', { name: /^Procesador/ });
  await cpu.fill('i5 1345U');
  const yaEsta = tec.getByRole('option', { name: /i5-1345U/ }).first();
  if (await yaEsta.isVisible().catch(() => false)) await yaEsta.click();
  else {
    await tec.getByRole('button', { name: /^Agregar «i5 1345U» al catálogo/ }).click();
    const alta = tec.getByRole('dialog', { name: /^Agregar al catálogo técnico/ });
    await alta.getByRole('combobox', { name: /^Fabricante/ }).fill('Intel');
    await alta.getByRole('combobox', { name: /^Familia/ }).fill('Core i5');
    await alta.getByLabel(/^Generación/).fill('13');
    await alta.getByLabel(/^Modelo exacto/).fill('i5-1345U');
    await alta.getByRole('button', { name: 'Guardar' }).click();
    await expect(alta).toHaveCount(0);
  }
  await expect(cpu).toHaveValue(/1345U/);
  for (const [campo, valor] of [['RAM (GB)', '16'], ['Almacenamiento (GB)', '512']]) {
    await unidad.getByRole('textbox', { name: campo, exact: true }).fill(valor);
  }
  await unidad.getByLabel('Serie').fill(serie);
  await expect(unidad.getByRole('button', { name: 'Guardar' })).toBeEnabled();
  await unidad.getByLabel('Serie').press('Enter');
  await expect(tec.getByText('completado', { exact: false }).first()).toBeVisible();

  // En la base: un activo del modelo, en bodega, en la sede del ingreso, con su costo y una sola alta en el kardex.
  const [a] = await consulta<any>('SELECT "ACT_Activo" ID, "ACT_Codigo_Interno" C, "ACT_Costo" COSTO, "SED_Sede" SEDE, "MOD_Modelo" M '
    + 'FROM "INV_ACTIVO" WHERE "ACT_Serie_Fabricante" = :s', { s: serie });
  expect(a, 'activo creado por el ingreso').toBeTruthy();
  r.laptop = { id: uuid(String(a.ID)), codigo: a.C };
  expect([Number(a.COSTO), Number(a.SEDE), Number(a.M), await estadoEnBd(r.laptop.id)]).toEqual([8500, SEDES.A, r.modelo, 'En Bodega']);
  expect(a.C).toMatch(/^RT[A-Z]{3}\d+$/);
  const k = await tiposKardex(r.laptop.id);
  test.info().annotations.push({ type: 'kardex tras el ingreso', description: k.join(', ') });
  // Una sola alta (la recepción) y, después, cada dato que el técnico completó: las 3 especificaciones
  // obligatorias y la serie. Ningún otro tipo de movimiento.
  expect(k[0]).toBe('RECEPCION');
  expect(k.filter((t) => t === 'RECEPCION')).toHaveLength(1);
  expect(k.filter((t) => t === 'ESPECIFICACION')).toHaveLength(3);
  expect(k.slice(1).every((t) => ['ESPECIFICACION', 'CAMBIO_DATOS'].includes(t)), k.join(', ')).toBe(true);

  // Compras ve el acta de recibido cuando TI completó.
  await compras.goto(ruta);
  await expect(compras.getByRole('button', { name: 'Acta de recibido' })).toBeVisible();
  await compras.context().close();
  await tec.context().close();
});

// ---------------------------------------------------------------------------------------------------------------
test('5. entrega de puesto en la interfaz, transferencia, mantenimiento, devolución y baja con aprobación', async ({ browser }) => {
  test.setTimeout(420_000);
  const admin = api.admin1;
  r.areaA = await area(SEDES.A);
  r.areaANombre = (await consulta<any>('SELECT "ARE_Nombre" N FROM "INV_AREA" WHERE "ARE_Area" = :a', { a: r.areaA }))[0].N as string;
  r.areaB = await area(SEDES.A);
  const pid = await persona(SEDES.A, 'Gabriela');
  const apellido = (await consulta<any>('SELECT "PER_Primer_Apellido" A FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(pid) }))[0].A as string;
  r.receptor = { id: pid, nombre: `Gabriela ${apellido}` };
  r.otraPersona = await persona(SEDES.A, 'Hugo');

  // --- Entrega de puesto, en la interfaz ---
  const page = await nuevaPagina(browser);
  await entrarConClave(page, cuentas.admin1);
  await irA(page, '/activos');
  await page.getByRole('button', { name: 'Entrega de puesto' }).first().click();
  const entrega = page.getByRole('dialog', { name: /Entrega de puesto/ });
  const buscar = entrega.getByPlaceholder('Código, serie, hostname o modelo');
  await buscar.fill(r.laptop!.codigo);
  await buscar.press('Enter');
  await expect(entrega.getByText(r.laptop!.codigo).first()).toBeVisible();
  await entrega.getByRole('combobox', { name: 'Persona que recibe' }).fill(apellido);
  await page.getByRole('option').filter({ hasText: apellido }).first().click();
  await entrega.getByRole('combobox', { name: 'Área de destino' }).fill(r.areaANombre);
  await page.getByRole('option').filter({ hasText: r.areaANombre }).first().click();
  await entrega.getByRole('button', { name: /Entregar 1 equipo/ }).click();
  await expect(page.getByText(`Se entregó 1 equipo a ${r.receptor.nombre}`, { exact: false })).toBeVisible();
  await page.context().close();

  const [mov] = await consulta<any>('SELECT "MOV_Movimiento" M, "ARE_Area" AR FROM "INV_MOVIMIENTO" WHERE "ACT_Activo" = :a AND "PER_Persona" = :p AND "MOV_Fecha_Devolucion" IS NULL',
    { a: hex(r.laptop!.id), p: hex(pid) });
  expect(mov, 'movimiento abierto de la entrega').toBeTruthy();
  expect(Number(mov.AR)).toBe(r.areaA);
  expect(await estadoEnBd(r.laptop!.id)).not.toBe('En Bodega');

  // Acta de la entrega: PDF real. Solo consulta no genera actas.
  const acta = await admin.get(`/api/v1/trazabilidad/acta/${mov.M}?formato=pdf`);
  expect(acta.status()).toBe(200);
  expect((await acta.body()).subarray(0, 4).toString()).toBe('%PDF');
  expect((await api.consulta.get(`/api/v1/trazabilidad/acta/${mov.M}`)).status()).toBe(403);

  // Regla: lo asignado no se reasigna, se transfiere.
  const tmo = (await consulta<any>('SELECT MIN("TMO_Tipo_Movimiento") T FROM "INV_TIPO_MOVIMIENTO" WHERE "TMO_Nombre" = \'Asignación\''))[0].T;
  const reasignar = { ACT_Activo: r.laptop!.id, PER_Persona: r.otraPersona, ARE_Area: r.areaB, TMO_Tipo_Movimiento: tmo, MOV_Motivo: 'Doble' };
  expect(await rechazo(await admin.post('/api/v1/trazabilidad/movimientos', { data: reasignar }), 409)).toBe('ASSET_ALREADY_ASSIGNED_USE_TRANSFER');
  const tr = await admin.post('/api/v1/trazabilidad/transferencia', {
    data: { ACT_Activo: r.laptop!.id, PER_Persona_Destino: r.otraPersona, ARE_Area_Destino: r.areaB, MOV_Motivo: 'Cambio de puesto' } });
  expect(tr.status(), await tr.text()).toBe(201);
  await rechazoSuave('transferir a la misma persona y área', await admin.post('/api/v1/trazabilidad/transferencia', {
    data: { ACT_Activo: r.laptop!.id, PER_Persona_Destino: r.otraPersona, ARE_Area_Destino: r.areaB, MOV_Motivo: 'Igual' } }));

  // Mantenimiento: lo abre el técnico, lo cierra TI; el técnico no ve costos.
  const tma = (await consulta<any>('SELECT MIN("TMA_Tipo_Mantenimiento") T FROM "INV_TIPO_MANTENIMIENTO"'))[0].T;
  const t = await api.tecnico.post('/api/v1/mantenimiento/', { data: { ACT_Activo: r.laptop!.id, PER_Persona_Solicita: r.otraPersona, TMA_Tipo_Mantenimiento: tma,
    MAN_Descripcion_Falla: 'La batería no carga', detalles: [{ DMA_Accion_Realizada: 'Diagnóstico', DMA_Costo_Item: 120 }] } });
  expect(t.status(), await t.text()).toBe(201);
  const ticket = await t.json();
  await rechazo(await api.tecnico.post('/api/v1/mantenimiento/', { data: { ACT_Activo: r.laptop!.id, PER_Persona_Solicita: r.otraPersona, TMA_Tipo_Mantenimiento: tma } }));
  // Un costo negativo no se acepta (422). Sin costo, el total sería la suma de las acciones anotadas.
  await rechazo(await admin.patch(`/api/v1/mantenimiento/${ticket.MAN_Mantenimiento}/cerrar`, { data: { MAN_Solucion: 'Cambio de batería', MAN_Costo_Total: -1 } }), 422);
  const cerrar = await admin.patch(`/api/v1/mantenimiento/${ticket.MAN_Mantenimiento}/cerrar`, { data: { MAN_Solucion: 'Cambio de batería', MAN_Costo_Total: 350 } });
  expect(cerrar.status(), await cerrar.text()).toBeLessThan(300);
  expect((await (await api.tecnico.get(`/api/v1/mantenimiento/${ticket.MAN_Mantenimiento}`)).json()).MAN_Costo_Total).toBeUndefined();
  await rechazoSuave('cerrar dos veces el mismo ticket', await admin.patch(`/api/v1/mantenimiento/${ticket.MAN_Mantenimiento}/cerrar`, { data: { MAN_Solucion: 'Otra vez' } }));

  // Devolución en buen estado: vuelve a bodega y no queda ningún movimiento abierto.
  const dev = await admin.post('/api/v1/trazabilidad/devolucion', { data: { ACT_Activo: r.laptop!.id, MOV_Motivo: 'Fin de proyecto', condicion: 'BUENO' } });
  expect(dev.status(), await dev.text()).toBe(200);
  await rechazo(await admin.post('/api/v1/trazabilidad/devolucion', { data: { ACT_Activo: r.laptop!.id, MOV_Motivo: 'Otra vez', condicion: 'BUENO' } }));
  const abiertos = await consulta<any>('SELECT COUNT(*) N FROM "INV_MOVIMIENTO" WHERE "ACT_Activo" = :a AND "MOV_Fecha_Devolucion" IS NULL', { a: hex(r.laptop!.id) });
  expect(Number(abiertos[0].N)).toBe(0);
  const detalle = await (await admin.get(`/api/v1/core/activos/${r.laptop!.id}`)).json();
  expect(detalle.estado_operativo.EOP_Nombre).toBe(await estadoEnBd(r.laptop!.id));

  // Trazabilidad: el kardex cuenta la historia en orden, con un hash distinto por evento.
  const k = await tiposKardex(r.laptop!.id);
  test.info().annotations.push({ type: 'kardex del equipo', description: k.join(' → ') });
  const orden = ['ASIGNACION', 'TRANSFERENCIA', 'DEVOLUCION'].map((x) => k.indexOf(x));
  expect(orden.every((i) => i > 0), k.join(',')).toBe(true);
  expect([...orden].sort((x, y) => x - y)).toEqual(orden);
  const cadena = await kardexDe(r.laptop!.id);
  expect(new Set(cadena.map((e) => e.KDX_HASH)).size).toBe(cadena.length);
  expect((await api.auditor.get(`/api/v1/trazabilidad/activo/${r.laptop!.id}/historial`)).status()).toBe(200);

  // Baja con separación de funciones: quien la pide no la aprueba, Compras tampoco; la aprueba el otro administrador.
  const baja = await admin.post(`/api/v1/core/activos/${r.laptop!.id}/baja`, { data: { motivo: 'OBSOLESCENCIA', destino: 'RECICLAJE' } });
  expect(baja.status(), await baja.text()).toBeLessThan(300);
  const apr = (await baja.json()).APR_Aprobacion;
  expect((await admin.post(`/api/v1/aprobaciones/${apr}/aprobar`, { data: {} })).status()).toBe(403);
  expect((await api.compras.post(`/api/v1/aprobaciones/${apr}/aprobar`, { data: {} })).status()).toBe(403);
  const ok = await api.admin2.post(`/api/v1/aprobaciones/${apr}/aprobar`, { data: {} });
  expect(ok.status(), await ok.text()).toBe(200);
  expect(await rechazo(await api.admin2.post(`/api/v1/aprobaciones/${apr}/rechazar`, { data: { comentario: 'Tarde' } }), 409)).toContain('APPROVAL_ALREADY_RESOLVED');
  expect(await estadoEnBd(r.laptop!.id)).toMatch(/Baja/i);
  expect((await tiposKardex(r.laptop!.id)).at(-1)).toMatch(/BAJA/);
  // Un equipo dado de baja no se entrega.
  await rechazo(await admin.post('/api/v1/trazabilidad/movimientos', { data: { ...reasignar, MOV_Motivo: 'Tras la baja' } }));

  const v = await (await api.auditor.get('/api/v1/inventario/kardex/verificar')).json();
  expect(v.integro, JSON.stringify(v.problemas)).toBe(true);
});

// ---------------------------------------------------------------------------------------------------------------
test('6. consumible con mínimo: la salida que lo cruza avisa al técnico una sola vez; sin stock no sale', async () => {
  const nombre = `Tóner recorrido ${s}`;
  const alta = await api.admin1.post('/api/v1/consumibles', { data: { CON_Nombre: nombre, CON_Stock_Minimo: 0, SED_Sede: SEDES.A } });
  expect(alta.status(), await alta.text()).toBe(201);
  const id = (await alta.json()).CON_Consumible;
  expect((await api.admin1.post(`/api/v1/consumibles/${id}/entrada`, { data: { MOC_Cantidad: 10, MOC_Motivo: 'Compra menor', precio_unitario: 45.5 } })).status()).toBe(201);
  await rechazo(await api.admin1.post(`/api/v1/consumibles/${id}/entrada`, { data: { MOC_Cantidad: -3 } }));
  await rechazo(await api.admin1.post(`/api/v1/consumibles/${id}/entrada`, { data: { MOC_Cantidad: 'diez' } }));
  const umbral = await api.tecnico.patch(`/api/v1/consumibles/${id}/umbrales`, { data: { CON_Stock_Objetivo: 20, CON_Minimo_Porcentaje: 25 } });
  expect(umbral.status(), await umbral.text()).toBeLessThan(300);
  await rechazo(await api.tecnico.patch(`/api/v1/consumibles/${id}/umbrales`, { data: { CON_Stock_Objetivo: 20, CON_Minimo_Porcentaje: 150 } }));
  expect((await api.tecnico.post(`/api/v1/consumibles/${id}/salida`, { data: { MOC_Cantidad: 6, MOC_Motivo: 'Impresora de recepción' } })).status()).toBe(201);
  const avisos = async () => ((await (await api.tecnico.get('/api/v1/me/notificaciones')).json()) as { items: { title: string }[] })
    .items.filter((n) => n.title.includes(nombre)).length;
  await expect.poll(avisos, { timeout: 30_000 }).toBe(1);
  expect((await api.tecnico.post(`/api/v1/consumibles/${id}/salida`, { data: { MOC_Cantidad: 1, MOC_Motivo: 'Otra' } })).status()).toBe(201);
  expect(await avisos()).toBe(1);
  expect(await rechazo(await api.tecnico.post(`/api/v1/consumibles/${id}/salida`, { data: { MOC_Cantidad: 50, MOC_Motivo: 'Demasiado' } }), 409)).toBe('INSUFFICIENT_STOCK');
  const [c] = await consulta<any>('SELECT "CON_Stock_Actual" S FROM "INV_CONSUMIBLE" WHERE "CON_Consumible" = :c', { c: id });
  expect(Number(c.S)).toBe(3);
  const movs = await consulta<any>('SELECT COUNT(*) N FROM "INV_MOVIMIENTO_CONSUMIBLE" WHERE "CON_Consumible" = :c', { c: id });
  expect(Number(movs[0].N)).toBe(3);
  expect((await api.consulta.post(`/api/v1/consumibles/${id}/salida`, { data: { MOC_Cantidad: 1, MOC_Motivo: 'x' } })).status()).toBe(403);
});

// ---------------------------------------------------------------------------------------------------------------
test('7. toma física, hoja de vida, cierre mensual y exportes coinciden con la base', async () => {
  test.setTimeout(480_000);
  const admin = api.admin1;
  const est = (await consulta<any>('SELECT MIN("EOP_Estado_Operativo") E FROM "INV_ESTADO_OPERATIVO" WHERE "EOP_Nombre" = \'En Bodega\''))[0].E;
  const base = { MOD_Modelo: r.modelo, TAC_Tipo_Activo: r.tipo, EOP_Estado_Operativo: est, SED_Sede: SEDES.A };
  const nuevo = await admin.post('/api/v1/core/activos', { data: { ...base, ACT_Serie_Fabricante: `RT2-${s}`, ACT_Fecha_Compra: '2026-11-15', ACT_Costo: 4200 } });
  expect(nuevo.status(), await nuevo.text()).toBe(201);
  const equipo = await nuevo.json();
  // Validaciones del alta: costo negativo, fecha de compra futura y serie repetida.
  await rechazo(await admin.post('/api/v1/core/activos', { data: { ...base, ACT_Serie_Fabricante: `RT3-${s}`, ACT_Costo: -1 } }));
  await rechazoSuave('fecha de compra en el futuro', await admin.post('/api/v1/core/activos', { data: { ...base, ACT_Serie_Fabricante: `RT4-${s}`, ACT_Fecha_Compra: '2099-01-01', ACT_Costo: 1 } }));
  await rechazoSuave('serie de fabricante repetida en el mismo modelo', await admin.post('/api/v1/core/activos', { data: { ...base, ACT_Serie_Fabricante: `RT2-${s}`, ACT_Costo: 1 } }));

  await conCerrojo('toma-sede-a', async () => {
    const previas = await (await admin.get('/api/v1/inventario/tomas')).json();
    for (const t of (Array.isArray(previas) ? previas : previas.items ?? []).filter((t: any) => t.TOM_Estado === 'ABIERTA' && t.SED_Sede === SEDES.A)) {
      await admin.post(`/api/v1/inventario/tomas/${t.TOM_Toma}/anular`, { data: { motivo: 'Recorrido' } });
    }
    const tr = await admin.post('/api/v1/inventario/tomas', { data: { SED_Sede: SEDES.A } });
    expect(tr.status(), await tr.text()).toBe(201);
    const toma = await tr.json();
    const leer = async (codigo: string, area: number = r.areaA) => {
      const x = await admin.post(`/api/v1/inventario/tomas/${toma.TOM_Toma}/lecturas`, { data: { codigo, ARE_Area: area } });
      expect(x.status(), await x.text()).toBe(201);
      return (await x.json()).TLE_Resultado;
    };
    // Recién dado de alta, el equipo está en la bodega de su sede, y ahí lo encuentra la toma.
    const bodega = Number(equipo.ARE_Area_Ubicacion);
    expect(bodega, 'el alta lo deja en la bodega de su sede').toBeGreaterThan(0);
    expect(await leer(equipo.ACT_Codigo_Interno, bodega)).toBe('ENCONTRADO');
    expect(await leer(equipo.ACT_Codigo_Interno, bodega)).toBe('REPETIDO');

    expect(await leer(r.laptop!.codigo)).toBe('DE_BAJA');
    expect(await leer(`NOEXISTE-${s}`)).toBe('NO_REGISTRADO');
    const cerrada = await cerrarToma(admin, toma.TOM_Toma);
    expect(cerrada.TOM_Estado).toBe('CERRADA');
    expect(cerrada.resumen.faltantes.map((f: any) => f.codigo)).not.toContain(equipo.ACT_Codigo_Interno);
    await rechazo(await admin.post(`/api/v1/inventario/tomas/${toma.TOM_Toma}/lecturas`, { data: { codigo: equipo.ACT_Codigo_Interno, ARE_Area: r.areaA } }));
  }, 420_000);

  const hv = await admin.get(`/api/v1/inventario/activos/${r.laptop!.id}/hoja-de-vida.pdf`);
  expect(hv.status()).toBe(200);
  expect((await hv.body()).subarray(0, 4).toString()).toBe('%PDF');
  const csv = await (await admin.get('/api/v1/export/activos.csv')).text();
  expect(csv).toContain(equipo.ACT_Codigo_Interno);
  const hoy = new Date();
  const periodo = `anio=${hoy.getFullYear()}&mes=${hoy.getMonth() + 1}&sede_id=${SEDES.A}`;
  const cierre = await api.compras.get(`/api/v1/inventario/cierre-mensual?${periodo}`);
  expect(cierre.status(), await cierre.text()).toBe(200);
  const xlsx = await api.compras.get(`/api/v1/inventario/cierre-mensual.xlsx?${periodo}`);
  expect(xlsx.status()).toBe(200);
  expect((await xlsx.body()).subarray(0, 2).toString()).toBe('PK');
  await rechazo(await api.compras.get(`/api/v1/inventario/cierre-mensual?anio=${hoy.getFullYear()}&mes=13&sede_id=${SEDES.A}`));
  // Solo consulta ve el equipo pero no su costo.
  const visto = await api.consulta.get(`/api/v1/core/activos/${equipo.ACT_Activo}`);
  expect(visto.status()).toBe(200);
  expect((await visto.json()).ACT_Costo).toBeUndefined();
  expect((await api.auditor.get('/api/v1/gov/auditoria?limit=50')).status()).toBe(200);
});

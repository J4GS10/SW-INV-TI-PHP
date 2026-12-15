/*
 * REPORTES, CONTABILIDAD Y DOCUMENTOS como los usa cada persona, con clics y con el rol que hace el trabajo: Compras lleva
 * las categorías contables; el técnico cuenta una toma, sigue sus faltantes y saca el acta de varias entregas; el
 * administrador de TI pide la baja de lo que no apareció, descarga el reporte de la toma, cierra y reabre el mes y es el
 * único que ve completo un documento de identidad; el auditor encuentra esa consulta y la exporta. Cada paso comprueba lo
 * que la persona ve, el archivo que recibe y lo que quedó en Oracle.
 */
import { readFileSync } from 'node:fs';
import { test, expect, type Browser, type Page, type Response } from '@playwright/test';
import { SEDES, consulta, ejecutar, iniciarSesionUi, irA, sesionApi, sinMesCerrado, sufijo, type Sesion } from '../soporte';
import { altaApi, area, hex, persona, tipoMovimiento, tipoYModelo } from '../datos';
import { pdfATexto } from '../qr';

test.describe.configure({ mode: 'serial' });
test.setTimeout(240_000);

const letras = (t: string): string => t.replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);
const s = letras(sufijo());
let ti: Sesion;
let cat: { tipo: number; modelo: number };

const abrir = async (browser: Browser, cuenta: string): Promise<Page> => {
  const p = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(p, cuenta);
  return p;
};
const uno = async (sql: string, b: Record<string, unknown> = {}): Promise<any> => (await consulta<any>(sql, b))[0];
/** La respuesta de la API que produce un clic (descargas y documentos): se espera antes de hacer clic. */
const respuestaDe = (p: Page, ruta: string | RegExp): Promise<Response> =>
  p.waitForResponse((r) => (typeof ruta === 'string' ? r.url().includes(ruta) : ruta.test(r.url())) && r.request().method() !== 'OPTIONS');
/**
 * El CSV tal como lo guarda la persona: el archivo descargado. (El cuerpo que Chromium entrega a Playwright llega ya
 * decodificado como texto, sin el BOM; el archivo conserva los bytes de la API.)
 */
const csvDe = async (p: Page, ruta: string, clic: () => Promise<void>): Promise<string> => {
  const [descarga, respuesta] = await Promise.all([p.waitForEvent('download'), respuestaDe(p, ruta), clic()]);
  expect(respuesta.status(), respuesta.url()).toBe(200);
  const crudo = readFileSync(await descarga.path());
  expect([crudo[0], crudo[1], crudo[2]], 'CSV con BOM UTF-8 (Excel lo abre con acentos)').toEqual([0xef, 0xbb, 0xbf]);
  return crudo.toString('utf8');
};

test.beforeAll(async () => {
  ti = await sesionApi('qa_reportes_ti');
  cat = await tipoYModelo();
});

test('Compras: registra una categoría contable y la corrige', async ({ browser }) => {
  // Las de corridas anteriores quedan inactivas (al final de la lista) y no desplazan las de la siembra.
  await ejecutar('UPDATE "FIN_ASSET_CATEGORY" SET "FAC_ACTIVE" = 0 WHERE "FAC_ACTIVE" = 1 AND "FAC_CODE" LIKE \'QA\\_%\' ESCAPE \'\\\'');
  const p = await abrir(browser, 'qa_compras_norte');
  const codigo = `QA_${s}`.toUpperCase();
  await irA(p, '/contabilidad/categorias');
  await p.getByRole('button', { name: 'Nueva categoría' }).click();
  const d = p.getByRole('dialog', { name: 'Nueva categoría' });
  await d.getByLabel('Código', { exact: false }).first().fill(codigo);
  await d.getByLabel('Nombre', { exact: false }).fill(`Aaa prueba ${s}`);
  await d.getByLabel('Tasa anual %', { exact: false }).fill('20');
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);
  // La tabla pagina de 25 en 25 y ordena por país y nombre: «Aaa…» queda en la primera página aunque la base ya traiga muchas.
  const fila = p.getByRole('row').filter({ hasText: `Aaa prueba ${s}` });
  await expect(fila).toBeVisible();
  const antes = await uno('SELECT "FAC_COUNTRY" P, "FAC_ANNUAL_RATE" T, "ROW_VERSION" V FROM "FIN_ASSET_CATEGORY" WHERE "FAC_CODE" = :c', { c: codigo });
  expect([antes.P, Number(antes.T)], 'país de la sede por omisión y la tasa tal como se escribió').toEqual(['GT', 20]);

  await fila.getByRole('button', { name: 'Editar' }).click();
  const e = p.getByRole('dialog', { name: /Editar/ });
  await e.getByLabel('Nombre', { exact: false }).fill(`Aaa corregido ${s}`);
  // Ya no se usa: se desactiva (las inactivas van al final de la lista).
  await e.getByLabel('Activa').uncheck();
  await e.getByRole('button', { name: 'Guardar' }).click();
  await expect(e).toHaveCount(0);
  await expect(fila).toHaveCount(0);
  const despues = await uno('SELECT "FAC_NAME" N, "FAC_ACTIVE" A, "ROW_VERSION" V FROM "FIN_ASSET_CATEGORY" WHERE "FAC_CODE" = :c', { c: codigo });
  expect([despues.N, Number(despues.A)]).toEqual([`Aaa corregido ${s}`, 0]);
  expect(Number(despues.V), 'la edición sube la versión (concurrencia optimista)').toBeGreaterThan(Number(antes.V));
  await p.context().close();
});

test('toma de un área: el técnico cuenta, sigue un faltante hasta que aparece; TI pide la baja del otro y baja el reporte', async ({ browser }) => {
  const zona = await area(SEDES.A);
  const { N: nombreZona } = await uno('SELECT "ARE_Nombre" N FROM "INV_AREA" WHERE "ARE_Area" = :a', { a: zona });
  // Un equipo queda en un área cuando se entrega allí (el alta no lo ubica): los tres, a una persona del área.
  const usuaria = await persona(SEDES.A, 'Toma');
  const ubicado = async (): Promise<any> => {
    const a = await altaApi(ti, cat.modelo, cat.tipo);
    const r = await ti.ctx.post('/api/v1/trazabilidad/movimientos', { data: { ACT_Activo: a.ACT_Activo, PER_Persona: usuaria, ARE_Area: zona,
      TMO_Tipo_Movimiento: await tipoMovimiento('Asignación'), MOV_Motivo: 'Puesto del área' } });
    expect(r.status(), await r.text()).toBe(201);
    return a;
  };
  const [leido, aparece, perdido] = [await ubicado(), await ubicado(), await ubicado()];
  const tecnico = await abrir(browser, 'qa_tecnico_norte');

  // El técnico abre la toma del área y lee el único equipo que encuentra.
  await irA(tecnico, '/inventario/tomas');
  await tecnico.getByRole('button', { name: 'Nueva toma' }).first().click();
  const nueva = tecnico.getByRole('dialog').last();
  await nueva.getByLabel('Sede', { exact: false }).click();
  await tecnico.getByRole('option', { name: 'QA Sede Norte' }).click();
  await nueva.getByLabel('Área', { exact: false }).click();
  await tecnico.getByRole('option', { name: new RegExp(nombreZona) }).click();
  // La respuesta de crear la toma (POST), no la recarga de la lista que puede llegar antes.
  const creada = tecnico.waitForResponse((r) => /\/inventario\/tomas$/.test(r.url()) && r.request().method() === 'POST');
  await nueva.getByRole('button', { name: 'Iniciar toma' }).click();
  const toma = await (await creada).json();
  await expect(tecnico.getByText(`Toma de inventario #${toma.TOM_Toma}`)).toBeVisible();
  const campo = tecnico.getByLabel('Código o número de serie');
  const lectura = respuestaDe(tecnico, `/tomas/${toma.TOM_Toma}/lecturas`);
  await campo.fill(leido.ACT_Codigo_Interno);
  await campo.press('Enter');
  expect((await lectura).status()).toBe(201);
  // Quien no exporta no ve el botón del reporte (cada rol ve solo lo que trabaja).
  await expect(tecnico.getByRole('button', { name: 'Descargar reporte' })).toHaveCount(0);
  await tecnico.getByRole('button', { name: 'Cerrar toma' }).first().click();
  const cierre = respuestaDe(tecnico, `/tomas/${toma.TOM_Toma}/cerrar`);
  await tecnico.getByRole('dialog').last().getByRole('button', { name: 'Cerrar toma' }).click();
  const resumen = await (await cierre).json();
  expect(resumen.resumen.faltantes.map((f: any) => f.codigo).sort()).toEqual([aparece.ACT_Codigo_Interno, perdido.ACT_Codigo_Interno].sort());

  // Faltantes: anota lo que investigó y, cuando el equipo aparece, lo marca como localizado.
  await irA(tecnico, '/inventario/tomas?vista=faltantes');
  const filaDe = (pg: Page, codigo: string) => pg.getByRole('row').filter({ hasText: codigo });
  await filaDe(tecnico, aparece.ACT_Codigo_Interno).getByRole('button', { name: 'Nota' }).click();
  const nota = tecnico.getByRole('dialog', { name: `Seguimiento de ${aparece.ACT_Codigo_Interno}` });
  await nota.getByLabel('Qué se investigó').fill('Se preguntó en el área: nadie lo ha visto.');
  await nota.getByRole('button', { name: 'Guardar nota' }).click();
  await expect(nota).toHaveCount(0);
  await filaDe(tecnico, aparece.ACT_Codigo_Interno).getByRole('button', { name: 'Localizado' }).click();
  const hallado = tecnico.getByRole('dialog', { name: `${aparece.ACT_Codigo_Interno} apareció` });
  await hallado.getByLabel('Explicación').fill('Estaba en la sala de reuniones.');
  await hallado.getByRole('button', { name: 'Marcar como localizado' }).click();
  await expect(hallado).toHaveCount(0);
  // El técnico no pide bajas: no se le ofrece el botón.
  await expect(filaDe(tecnico, perdido.ACT_Codigo_Interno).getByRole('button', { name: 'Baja' })).toHaveCount(0);
  const estadoDe = async (a: any) => (await uno('SELECT "FAL_Estado" E FROM "INV_FALTANTE" WHERE "ACT_Activo" = :a ORDER BY "FAL_Faltante" DESC FETCH FIRST 1 ROWS ONLY',
    { a: hex(a.ACT_Activo) })).E;
  expect(await estadoDe(aparece)).toBe('LOCALIZADO');
  await tecnico.context().close();

  // TI pide la baja del que no apareció (la aprueba otro administrador) y descarga el reporte de la toma.
  const admin = await abrir(browser, 'qa_reportes_ti');
  await irA(admin, '/inventario/tomas?vista=faltantes');
  await filaDe(admin, perdido.ACT_Codigo_Interno).getByRole('button', { name: 'Baja' }).click();
  const baja = admin.getByRole('dialog', { name: `Baja por pérdida o robo de ${perdido.ACT_Codigo_Interno}` });
  await baja.getByLabel('Documento de respaldo').fill(`DEN-${s}`);
  await baja.getByLabel('Explicación').fill('No apareció tras revisar el área y preguntar al personal.');
  await baja.getByRole('button', { name: 'Solicitar baja' }).click();
  await expect(baja).toHaveCount(0);
  expect(await estadoDe(perdido)).toBe('BAJA_SOLICITADA');
  const solicitud = await uno('SELECT a."APR_Estado" E FROM "INV_FALTANTE" f JOIN "INV_APROBACION" a ON a."APR_Aprobacion" = f."APR_Aprobacion" '
    + 'WHERE f."ACT_Activo" = :a', { a: hex(perdido.ACT_Activo) });
  expect(solicitud.E, 'la baja queda pendiente de otra persona').toBe('PENDIENTE');

  await irA(admin, '/inventario/tomas');
  await admin.getByRole('row').filter({ hasText: nombreZona }).first().click();
  const csv = await csvDe(admin, `/tomas/${toma.TOM_Toma}/reporte.csv`,
    () => admin.getByRole('button', { name: 'Descargar reporte' }).click());
  // Solo lo que no estaba donde debía, con el área que ve la persona (no su número interno).
  const filas = csv.replace(/^\uFEFF/, '').trim().split(/\r?\n/);
  expect(filas[0]).toBe('Resultado,Código,Área');
  for (const a of [aparece, perdido]) {
    expect(filas.find((f) => f.includes(a.ACT_Codigo_Interno)), `el reporte trae ${a.ACT_Codigo_Interno}`).toMatch(new RegExp(`^FALTANTE,${a.ACT_Codigo_Interno},.+› ${nombreZona}$`));
  }
  expect(csv, 'el equipo que se encontró no es una excepción').not.toContain(leido.ACT_Codigo_Interno);
  await admin.context().close();
});

test('acta de varias entregas: el técnico elige dos movimientos de la misma persona y saca una sola acta', async ({ browser }) => {
  const quien = await persona(SEDES.A, 'Acta');
  const { AP } = await uno('SELECT "PER_Primer_Apellido" AP FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(quien) });
  const donde = await area(SEDES.A);
  const equipos = [await altaApi(ti, cat.modelo, cat.tipo), await altaApi(ti, cat.modelo, cat.tipo)];
  for (const a of equipos) {
    const r = await ti.ctx.post('/api/v1/trazabilidad/movimientos', { data: { ACT_Activo: a.ACT_Activo, PER_Persona: quien, ARE_Area: donde,
      TMO_Tipo_Movimiento: await tipoMovimiento('Asignación'), MOV_Motivo: 'Puesto nuevo' } });
    expect(r.status(), await r.text()).toBe(201);
  }
  const p = await abrir(browser, 'qa_tecnico_norte');
  await irA(p, `/operaciones/movimientos?q=${encodeURIComponent(AP)}`);
  for (const a of equipos) await p.getByRole('checkbox', { name: `Seleccionar el movimiento de ${a.ACT_Codigo_Interno}` }).check();
  await expect(p.getByText('2 movimientos seleccionados')).toBeVisible();
  const acta = respuestaDe(p, '/trazabilidad/acta/lote');
  await p.getByRole('button', { name: 'Acta (PDF)' }).click();
  const r = await acta;
  expect(r.status()).toBe(200);
  expect(r.headers()['content-type']).toContain('application/pdf');
  const texto = await pdfATexto(await r.body());
  // El formato de la empresa identifica cada equipo por su nombre de host y su serie; la persona, por su nombre.
  for (const a of equipos) {
    expect(texto, `el acta trae ${a.ACT_Hostname}`).toContain(a.ACT_Hostname);
    expect(texto, `el acta trae ${a.ACT_Serie_Fabricante}`).toContain(a.ACT_Serie_Fabricante);
  }
  expect(texto).toContain(`Acta ${AP}`);
  const visor = p.getByRole('dialog', { name: /Acta_Unificada/ });
  await expect(visor).toBeVisible();
  await visor.getByRole('button', { name: 'Cerrar' }).click();
  await p.context().close();
});

test('cierre del mes: TI cierra el mes anterior de su sede, baja el Excel y lo reabre con motivo', async ({ browser }) => sinMesCerrado(async () => {
  const hoy = new Date();
  const anterior = new Date(hoy.getFullYear(), hoy.getMonth() - 1, 1);
  const [anio, mes] = [anterior.getFullYear(), anterior.getMonth() + 1];
  const nombreMes = anterior.toLocaleDateString('es-GT', { month: 'long' });
  const vigente = async () => uno('SELECT COUNT(*) N FROM TRC_MONTH_END_CLOSE WHERE MEC_SED_SITE = :s AND MEC_YEAR = :y AND MEC_MONTH = :m '
    + 'AND MEC_REOPENED_AT IS NULL', { s: SEDES.A, y: anio, m: mes });
  const importacion = async () => (await (await ti.ctx.get('/api/v1/productividad/importar/activos/estado')).json()).disponible;
  const p = await abrir(browser, 'qa_reportes_ti');
  try {
    expect(Number((await vigente()).N), 'el mes empieza abierto').toBe(0);
    await irA(p, '/contabilidad/cierre');
    await p.getByLabel('Mes', { exact: true }).click();
    await p.getByRole('option', { name: new RegExp(`^${nombreMes}$`, 'i') }).click();
    await p.getByLabel('Año', { exact: true }).click();
    await p.getByRole('option', { name: String(anio), exact: true }).click();
    await p.getByLabel('Sede', { exact: true }).click();
    await p.getByRole('option', { name: 'QA Sede Norte' }).click();

    await p.getByRole('button', { name: 'Cerrar el mes' }).click();
    const cierre = respuestaDe(p, '/inventario/cierre-mensual/cerrar');
    await p.getByRole('dialog').last().getByRole('button', { name: 'Cerrar el mes' }).click();
    expect((await cierre).status(), 'el cierre se crea').toBe(201);
    await expect(p.getByText('Cerrado por', { exact: false })).toBeVisible();
    expect(Number((await vigente()).N)).toBe(1);
    expect(await importacion(), 'con un mes cerrado ya no se importa desde Excel').toBe(false);

    const excel = respuestaDe(p, '/inventario/cierre-mensual.xlsx');
    await p.getByRole('button', { name: 'Exportar a Excel' }).click();
    const x = await excel;
    expect(x.status()).toBe(200);
    expect((await x.body()).subarray(0, 2).toString(), 'un .xlsx es un ZIP').toBe('PK');

    await p.getByRole('button', { name: 'Reabrir el mes' }).click();
    const d = p.getByRole('dialog', { name: new RegExp(`Reabrir ${nombreMes} de ${anio}`, 'i') });
    const motivo = `Factura de ${nombreMes} registrada tarde (${s}).`;
    await d.getByLabel('Motivo de la reapertura', { exact: false }).fill(motivo);
    const reapertura = respuestaDe(p, '/inventario/cierre-mensual/reabrir');
    await d.getByRole('button', { name: 'Reabrir el mes' }).click();
    expect((await reapertura).status()).toBe(200);
    await expect(d).toHaveCount(0);
    // El historial del mes conserva quién cerró, quién reabrió y por qué.
    await expect(p.getByText(`Motivo: ${motivo}`, { exact: false })).toBeVisible();
    const foto = await uno('SELECT MEC_REOPEN_REASON R FROM TRC_MONTH_END_CLOSE WHERE MEC_SED_SITE = :s AND MEC_YEAR = :y AND MEC_MONTH = :m '
      + 'ORDER BY MEC_REOPENED_AT DESC NULLS LAST FETCH FIRST 1 ROWS ONLY', { s: SEDES.A, y: anio, m: mes });
    expect(foto.R, 'la foto del cierre se conserva con el motivo').toBe(motivo);
    expect(Number((await vigente()).N)).toBe(0);
    expect(await importacion()).toBe(true);
  } finally {
    // Si la prueba se cortó con el mes cerrado, se reabre: un cierre vigente bloquea la importación de toda la suite.
    if (Number((await vigente()).N) > 0) {
      await ti.ctx.post('/api/v1/inventario/cierre-mensual/reabrir', { data: { anio, mes, sede_id: SEDES.A, motivo: 'Limpieza tras una prueba cortada' } });
    }
    await p.context().close();
  }
}));

test('documento de identidad: solo TI lo ve completo, queda en la auditoría sin el número y el auditor lo exporta', async ({ browser }, info) => {
  const numero = String(10_000_000 + Math.floor(Math.random() * 89_999_999));
  const apellido = `Documento${s}`;
  const dep = (await uno('SELECT MIN("DEP_Departamento") V FROM "INV_DEPARTAMENTO" WHERE "DEP_Activo" = 1')).V;
  const car = (await uno('SELECT MIN("CAR_Cargo") V FROM "INV_CARGO" WHERE "CAR_Es_Jefatura" = 0')).V;
  const alta = await ti.ctx.post('/api/v1/org/personas', { data: { PER_Primer_Nombre: 'Rosa', PER_Primer_Apellido: apellido, SED_Sede: SEDES.A,
    PER_Email_Corporativo: `rosa.${s}@qa.inventario.local`, DEP_Departamento: Number(dep), CAR_Cargo: Number(car),
    national_id: { country: 'PE', number: numero } } });
  expect(alta.status(), await alta.text()).toBe(201);
  const id = (await alta.json()).PER_Persona as string;

  // Quien no es ADMIN_TI no lo obtiene ni pidiéndolo a la API.
  const tecnico = await sesionApi('qa_tecnico_norte');
  expect((await tecnico.ctx.get(`/api/v1/org/personas/${id}/documento`)).status()).toBe(403);

  const admin = await abrir(browser, 'qa_reportes_ti');
  await irA(admin, `/empleados?q=${encodeURIComponent(apellido)}`);
  const fila = admin.getByRole('row').filter({ hasText: apellido });
  await fila.getByRole('button', { name: /^(Más acciones|Acciones)/ }).click();
  await admin.getByRole('menuitem', { name: 'Editar' }).click();
  const d = admin.getByRole('dialog', { name: 'Editar' });
  const guardado = d.getByTestId('national-id-saved');
  await expect(guardado, 'sin pedirlo, solo las últimas cifras').not.toContainText(numero);
  const consulta1 = respuestaDe(admin, `/org/personas/${id}/documento`);
  await d.getByRole('button', { name: 'Ver completo (queda registrado)' }).click();
  const r = await consulta1;
  expect(r.status()).toBe(200);
  expect(r.headers()['cache-control'], 'el navegador no lo guarda').toContain('no-store');
  await expect(guardado).toContainText(numero);
  await d.getByRole('button', { name: 'Cancelar' }).click();
  await admin.context().close();

  const [registro] = await consulta<any>('SELECT "AUD_Snapshot_JSON" J FROM "INV_AUDITORIA_SISTEMA" WHERE "AUD_Accion" = \'VIEW_NATIONAL_ID\' '
    + 'AND "AUD_Snapshot_JSON" LIKE :p ORDER BY "AUD_Fecha_Hora" DESC', { p: `%${apellido}%` });
  expect(registro, 'la consulta queda en la auditoría').toBeTruthy();
  expect(String(registro.J), 'el número nunca entra en la auditoría').not.toContain(numero);

  // El auditor la encuentra en Auditoría y la exporta; el archivo tampoco lleva el número.
  const auditor = await abrir(browser, 'qa_auditor');
  await irA(auditor, '/auditoria');
  // En el celular los filtros empiezan plegados.
  const filtros = auditor.getByRole('search', { name: 'Filtros' }).getByRole('button', { name: 'Filtros', exact: true });
  if (info.project.name.startsWith('movil')) await filtros.click();
  await auditor.getByLabel('Acción', { exact: true }).click();
  await auditor.getByRole('option', { name: 'Consulta de documento de identidad' }).click();
  await expect(auditor.getByRole('row').filter({ hasText: 'Consulta de documento de identidad' }).first()).toBeVisible();
  const csv = await csvDe(auditor, '/gov/auditoria.csv', () => auditor.getByRole('button', { name: 'Exportar', exact: true }).click());
  expect(csv).toContain(apellido);
  expect(csv).not.toContain(numero);
  await auditor.context().close();
});

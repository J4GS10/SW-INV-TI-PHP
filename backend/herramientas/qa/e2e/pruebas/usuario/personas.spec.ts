/*
 * EMPLEADOS como los trabaja una persona, todo con clics: registrar, corregir, quitar un duplicado, pasar a alguien
 * a otro país con el precio acordado de su equipo y darle salida. Y la regla de seguridad del correo: el de quien tiene
 * cuenta no lo cambia quien lleva el padrón, sino el administrador del sistema desde Usuarios y accesos.
 */
import { test, expect, type Locator, type Page } from '@playwright/test';
import { SEDES, consulta, ejecutar, iniciarSesionUi, irA, sesionApi, sufijo, usuario, type Sesion } from '../soporte';
import { altaApi, area, hex, persona, tipoMovimiento, tipoYModelo, uuid } from '../datos';
import { pdfATexto } from '../qr';

test.describe.configure({ mode: 'serial' });
test.setTimeout(240_000);

const letras = (t: string): string => t.replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);
const s = letras(sufijo());
let ti: Sesion;
let pagina: Page;

const elegir = async (d: Locator, campo: RegExp, opcion: RegExp | string): Promise<void> => {
  await d.getByRole('combobox', { name: campo }).click();
  await pagina.getByRole('option', { name: opcion }).first().click();
};
const fila = (texto: string): Locator => pagina.getByRole('row').filter({ hasText: texto });
const buscar = async (texto: string): Promise<void> => {
  await irA(pagina, `/empleados?q=${encodeURIComponent(texto)}`);
  await expect(fila(texto).first()).toBeVisible();
};
const menuDe = async (texto: string, opcion: string | RegExp): Promise<void> => {
  await fila(texto).getByRole('button', { name: /^(Más acciones|Acciones)/ }).click();
  await pagina.getByRole('menuitem', { name: opcion }).click();
};
const correoDe = async (id: string): Promise<string> =>
  (await consulta<any>('SELECT "PER_Email_Corporativo" C FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(id) }))[0].C;

test.beforeAll(async ({ browser }) => {
  ti = await sesionApi('qa_jefe_ti');
  pagina = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(pagina, 'qa_admin_ti');
});
test.afterAll(async () => { await pagina.context().close(); });

test('registrar un empleado y corregir sus datos', async () => {
  await irA(pagina, '/empleados');
  await pagina.getByRole('button', { name: 'Registrar sin entregar equipos' }).click();
  const d = pagina.getByRole('dialog', { name: 'Nuevo empleado' });
  // Vacío no se guarda: el formulario sigue abierto y dice qué falta.
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toBeVisible();
  await d.getByLabel('Primer nombre', { exact: false }).fill('Marta');
  await d.getByLabel('Primer apellido', { exact: false }).fill(`Alta${s}`);
  await d.getByLabel('Correo corporativo', { exact: false }).fill(`marta.${s}@qa.inventario.local`);
  await elegir(d, /^Departamento/, /./);
  await elegir(d, /^Cargo/, /./);
  await elegir(d, /^Sede/, /QA Sede Norte/);
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);

  await buscar(`Alta${s}`);
  await menuDe(`Alta${s}`, 'Editar');
  const e = pagina.getByRole('dialog', { name: 'Editar' });
  // Sin cuenta, quien lleva el padrón corrige el correo.
  await e.getByLabel('Correo corporativo', { exact: false }).fill(`marta.nueva.${s}@qa.inventario.local`);
  await e.getByLabel('Segundo nombre', { exact: false }).fill('Elena');
  await e.getByRole('button', { name: 'Guardar' }).click();
  await expect(e).toHaveCount(0);
  const [p] = await consulta<any>('SELECT "PER_Segundo_Nombre" N, "PER_Email_Corporativo" C, "SED_Sede" S FROM "INV_PERSONA" WHERE "PER_Primer_Apellido" = :a', { a: `Alta${s}` });
  expect([p.N, p.C, Number(p.S)]).toEqual(['Elena', `marta.nueva.${s}@qa.inventario.local`, SEDES.A]);
});

test('el correo de quien tiene cuenta no se cambia en Empleados, sino en Usuarios y accesos', async ({ browser }) => {
  const u = usuario('qa_cambio');
  // La siembra pone el usuario como apellido («qa_cambio») y el formulario, con razón, no acepta el guion bajo:
  // se le da un apellido de persona para que lo único en juego sea el correo.
  const apellido = `Cambio${s}`;
  await ejecutar('UPDATE "INV_PERSONA" SET "PER_Primer_Apellido" = :a WHERE "PER_Persona" = (SELECT "PER_Persona" FROM "INV_USUARIO" WHERE "USU_Username" = :u)',
    { a: apellido, u: u.username });
  await buscar(apellido);
  await menuDe(apellido, 'Editar');
  const d = pagina.getByRole('dialog', { name: 'Editar' });
  await expect(d.getByText('su correo lo cambia quien administra las cuentas', { exact: false })).toBeVisible();
  await expect(d.getByRole('textbox', { name: /^Correo corporativo/ })).toHaveCount(0);
  // Lo demás sí se guarda.
  await d.getByLabel('Segundo nombre', { exact: false }).fill('Prueba');
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);
  const [{ P }] = await consulta<any>('SELECT "PER_Persona" P FROM "INV_USUARIO" WHERE "USU_Username" = :u', { u: u.username });
  const id = uuid(String(P));
  // Tampoco saltándose la pantalla.
  const directo = await ti.ctx.patch(`/api/v1/org/personas/${id}`, { data: { PER_Email_Corporativo: `robo.${s}@qa.inventario.local` } });
  expect([directo.status(), (await directo.json()).detail]).toEqual([403, 'PERSON_EMAIL_BELONGS_TO_ACCOUNT']);
  expect(await correoDe(id)).toBe(u.correo);

  // El administrador del sistema sí, y vuelve a dejarlo como estaba.
  const raiz = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(raiz, 'qa_superadmin');
  for (const correo of [`cambiado.${s}@qa.inventario.local`, u.correo]) {
    await irA(raiz, '/usuarios');
    await raiz.getByPlaceholder('Buscar por nombre, usuario o correo...').fill(u.username);
    await raiz.getByRole('button', { name: /^Acciones para/ }).first().click();
    await raiz.getByRole('menuitem', { name: 'Editar' }).click();
    const e = raiz.getByRole('dialog').filter({ hasText: 'A este correo llegan los enlaces' });
    await e.getByLabel('Correo corporativo', { exact: false }).fill(correo);
    await e.getByRole('button', { name: 'Guardar' }).click();
    await expect(e).toHaveCount(0);
    expect(await correoDe(id)).toBe(correo);
  }
  await raiz.context().close();
});

test('la misma persona registrada dos veces se une en una sola ficha', async () => {
  const [bien, mal] = [await persona(SEDES.A, 'Julia'), await persona(SEDES.A, 'Julya')];
  await ejecutar('UPDATE "INV_PERSONA" SET "PER_Primer_Apellido" = :a WHERE "PER_Persona" IN (:x, :y)', { a: `Doble${s}`, x: hex(bien), y: hex(mal) });
  const cat = await tipoYModelo();
  const equipo = await altaApi(ti, cat.modelo, cat.tipo);
  const asignado = await ti.ctx.post('/api/v1/trazabilidad/movimientos', { data: { ACT_Activo: equipo.ACT_Activo, PER_Persona: mal, ARE_Area: await area(SEDES.A),
    TMO_Tipo_Movimiento: await tipoMovimiento('Asignación'), MOV_Motivo: 'Puesto' } });
  expect(asignado.status(), await asignado.text()).toBe(201);

  await buscar(`Doble${s}`);
  await menuDe('Julya', 'Unir con otra persona');
  const d = pagina.getByRole('dialog', { name: /Fusionar «Julya/ });
  // Por el apellido de esta corrida: puede haber otras «Julia» registradas.
  await d.getByRole('combobox', { name: 'Fusionar en' }).fill(`Doble${s}`);
  await pagina.getByRole('option').filter({ hasText: 'Julia' }).filter({ hasText: `Doble${s}` }).first().click();
  await expect(d.getByText('Esta unión no se puede deshacer.')).toBeVisible();
  await d.getByRole('button', { name: 'Fusionar', exact: true }).click();
  await expect(d).toHaveCount(0);

  const [dup] = await consulta<any>('SELECT "PER_Estado" E, "PER_Merged_Into" M FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(mal) });
  expect([Number(dup.E), String(dup.M).toLowerCase()]).toEqual([0, hex(bien)]);
  // El equipo quedó con la persona que permanece, y su ficha lo muestra.
  await irA(pagina, `/empleados/${bien}`);
  await expect(pagina.getByText(equipo.ACT_Codigo_Interno).first()).toBeVisible();
});

test('cambio de país: un equipo se queda y otro pasa con el precio acordado, que queda en su historial', async () => {
  // Una sede en otro país, como la tendría la empresa.
  const uno = async (sql: string, b: Record<string, unknown> = {}): Promise<number> => Number((await consulta<any>(sql, b))[0]?.V);
  let pais = await uno('SELECT MIN("PAI_Pais") V FROM "INV_PAIS" WHERE UPPER("PAI_Codigo_ISO") = \'EC\'');
  if (!pais) {
    const r = await ti.ctx.post('/api/v1/geo/paises', { data: { PAI_Nombre: 'Ecuador', PAI_Codigo_ISO: 'EC', PAI_Moneda: 'USD' } });
    expect(r.status(), await r.text()).toBe(201);
    pais = (await r.json()).PAI_Pais;
  }
  const est = await (await ti.ctx.post('/api/v1/geo/estados', { data: { EST_Nombre: `Pichincha ${s}`, PAI_Pais: pais } })).json();
  const mun = await (await ti.ctx.post('/api/v1/geo/municipios', { data: { MUN_Nombre: `Quito ${s}`, EST_Estado: est.EST_Estado } })).json();
  const sede = await (await ti.ctx.post('/api/v1/geo/sedes', { data: { SED_Nombre: `QA Quito ${s}`, MUN_Municipio: mun.MUN_Municipio } })).json();
  await area(sede.SED_Sede);

  const quien = await persona(SEDES.A, 'Viajera');
  const cat = await tipoYModelo();
  const [queda, pasa] = [await altaApi(ti, cat.modelo, cat.tipo, { ACT_Costo: 900, ACT_Moneda: 'USD' }), await altaApi(ti, cat.modelo, cat.tipo, { ACT_Costo: 1200, ACT_Moneda: 'USD' })];
  const aqui = await area(SEDES.A);
  for (const a of [queda, pasa]) {
    const r = await ti.ctx.post('/api/v1/trazabilidad/movimientos', { data: { ACT_Activo: a.ACT_Activo, PER_Persona: quien, ARE_Area: aqui,
      TMO_Tipo_Movimiento: await tipoMovimiento('Asignación'), MOV_Motivo: 'Puesto' } });
    expect(r.status(), await r.text()).toBe(201);
  }

  await irA(pagina, `/empleados/${quien}`);
  await pagina.getByRole('button', { name: 'Cambio de país' }).click();
  const d = pagina.getByRole('dialog', { name: 'Cambio de país' });
  const confirmar = d.getByRole('button', { name: 'Cambiar de país' });
  await expect(confirmar).toBeDisabled();
  await elegir(d, /^Nueva sede/, new RegExp(`QA Quito ${s}`));
  await d.getByLabel('Código de empleado').fill(`EC-${s}`);
  await d.getByLabel(new RegExp(pasa.ACT_Codigo_Interno)).first().check();
  await d.getByRole('combobox', { name: /^Área donde quedan/ }).click();
  await pagina.getByRole('option').first().click();
  // Antes de acordar el precio, las sedes miran el informe de traslado: costo, depreciación, valor neto y custodios.
  const informe = pagina.waitForResponse((r) => r.url().includes('/api/v1/accounting/transfer-report'));
  await d.getByRole('button', { name: 'Ver informe' }).click();
  const pdf = await informe;
  expect(pdf.status()).toBe(200);
  expect(pdf.headers()['content-type']).toContain('application/pdf');
  const texto = await pdfATexto(await pdf.body());
  expect(texto).toContain(pasa.ACT_Codigo_Interno);
  expect(texto, 'solo los equipos marcados para pasar').not.toContain(queda.ACT_Codigo_Interno);
  // Como en la pantalla (es-GT): moneda delante y separador de miles.
  expect(texto, 'el costo, con su moneda y en el formato del idioma').toMatch(/USD\s1,200\.00/);
  const visor = pagina.getByRole('dialog', { name: /Informe de traslado/ });
  await expect(visor).toBeVisible();
  await visor.getByRole('button', { name: 'Cerrar' }).click();
  // Sin precio acordado no se confirma.
  await expect(confirmar).toBeDisabled();
  await d.getByRole('combobox', { name: new RegExp(`^Precio acordado de ${pasa.ACT_Codigo_Interno}`) }).click();
  await expect(pagina.getByRole('option', { name: /^Valor neto: / })).toBeVisible();
  await expect(pagina.getByRole('option', { name: /^Costo de compra: .*1,200\.00/ })).toBeVisible();
  await pagina.getByRole('option', { name: 'Otro monto' }).click();
  await expect(confirmar).toBeDisabled();
  await d.getByLabel(new RegExp(`^Monto acordado de ${pasa.ACT_Codigo_Interno}`)).fill('750.50');
  await expect(confirmar).toBeEnabled();
  await confirmar.click();
  await expect(d).toHaveCount(0);

  // En la ficha de la persona queda el empleo anterior; en los activos, cada sede con lo suyo.
  await expect(pagina.getByText('Guatemala').first()).toBeVisible();
  const sedeDe = async (a: any): Promise<number> => uno('SELECT "SED_Sede" V FROM "INV_ACTIVO" WHERE "ACT_Activo" = :a', { a: hex(a.ACT_Activo) });
  expect([await sedeDe(queda), await sedeDe(pasa)]).toEqual([SEDES.A, sede.SED_Sede]);
  const [precio] = await consulta<any>('SELECT FAT_PRICE_BASIS B, FAT_AGREED_PRICE P, FAT_CURRENCY C, FAT_ACQUISITION_COST K FROM FIN_ASSET_TRANSFER WHERE FAT_ACT_ASSET = :a', { a: hex(pasa.ACT_Activo) });
  expect([precio.B, Number(precio.P), precio.C, Number(precio.K)]).toEqual(['OTHER', 750.5, 'USD', 1200]);

  await irA(pagina, `/activos/${pasa.ACT_Codigo_Interno}`);
  await pagina.getByRole('tab', { name: 'Valor contable' }).click();
  await expect(pagina.getByText('Traslados entre países')).toBeVisible();
  await expect(pagina.getByRole('row').filter({ hasText: `QA Quito ${s}` }).filter({ hasText: /750\.50/ })).toBeVisible();
});

test('salida: devuelve todo y deja a la persona inactiva; se puede reactivar', async () => {
  const quien = await persona(SEDES.A, 'Saliente');
  const apellido = `Salida${s}`;
  await ejecutar('UPDATE "INV_PERSONA" SET "PER_Primer_Apellido" = :a WHERE "PER_Persona" = :p', { a: apellido, p: hex(quien) });
  const cat = await tipoYModelo();
  const a = await altaApi(ti, cat.modelo, cat.tipo);
  await ti.ctx.post('/api/v1/trazabilidad/movimientos', { data: { ACT_Activo: a.ACT_Activo, PER_Persona: quien, ARE_Area: await area(SEDES.A),
    TMO_Tipo_Movimiento: await tipoMovimiento('Asignación'), MOV_Motivo: 'Puesto' } });
  await irA(pagina, `/empleados/${quien}`);
  await pagina.getByRole('button', { name: 'Registrar salida y descargo de activos' }).click();
  const d = pagina.getByRole('dialog', { name: 'Salida de empleado' });
  await expect(d.getByText(a.ACT_Codigo_Interno)).toBeVisible();
  const confirmar = d.getByRole('button', { name: 'Confirmar salida' });
  await expect(confirmar).toBeDisabled();
  await d.getByLabel('Entiendo que esta acción no se puede deshacer').check();
  await confirmar.click();
  await expect.poll(async () => Number((await consulta<any>('SELECT "PER_Estado" E FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(quien) }))[0].E)).toBe(0);
  const [vigentes] = await consulta<any>('SELECT COUNT(*) N FROM "INV_MOVIMIENTO" WHERE "ACT_Activo" = :a AND "MOV_Fecha_Devolucion" IS NULL', { a: hex(a.ACT_Activo) });
  expect(Number(vigentes.N)).toBe(0);
  await buscar(apellido);
  await menuDe(apellido, /^Reactivar empleado/);
  await expect.poll(async () => Number((await consulta<any>('SELECT "PER_Estado" E FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(quien) }))[0].E)).toBe(1);
});

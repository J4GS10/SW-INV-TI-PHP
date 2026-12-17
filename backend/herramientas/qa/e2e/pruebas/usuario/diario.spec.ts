/*
 * EL DÍA A DÍA de quien usa el sistema, todo con clics y con el rol que hace cada trabajo: el técnico asigna, repara,
 * entrega consumibles y lleva la red; Compras lleva proveedores; TI lleva software, catálogos y bajas; y cualquiera ajusta
 * su cuenta. Cada paso comprueba lo que la persona ve y lo que quedó guardado en Oracle.
 */
import { test, expect, type Locator, type Page } from '@playwright/test';
import { SEDES, consulta, iniciarSesionUi, irA, sesionApi, sufijo, type Sesion } from '../soporte';
import { altaApi, area, hex, persona, tipoYModelo } from '../datos';

test.setTimeout(240_000);
const letras = (t: string): string => t.replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);

const abrir = async (browser: any, cuenta: string): Promise<Page> => {
  const p = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(p, cuenta);
  return p;
};
/** Escribe en un buscador desplegable y elige la primera opción que coincide. */
const buscarYElegir = async (p: Page, campo: Locator, texto: string): Promise<void> => {
  // Una sugerencia que llega justo entre la selección y la escritura de fill() deja los dos textos juntos.
  await expect(async () => {
    await campo.fill(texto);
    await expect(campo).toHaveValue(texto, { timeout: 500 });
  }).toPass({ timeout: 15_000 });
  await p.getByRole('option').filter({ hasText: texto }).first().click();
};
const primeraOpcion = async (p: Page, campo: Locator): Promise<void> => {
  await campo.click();
  await p.getByRole('option').first().click();
};
const confirmar = async (p: Page, boton: string | RegExp): Promise<void> =>
  p.getByRole('dialog').last().getByRole('button', { name: boton }).click();
const cuenta = async (sql: string, b: Record<string, unknown> = {}): Promise<number> => Number((await consulta<any>(sql, b))[0]?.V);

test('técnico: asigna un equipo, abre un ticket, anota lo que hizo, lo cierra y recibe el equipo', async ({ browser }) => {
  const ti: Sesion = await sesionApi('qa_jefe_ti');
  const cat = await tipoYModelo();
  const a = await altaApi(ti, cat.modelo, cat.tipo);
  const quien = await persona(SEDES.A, 'Recibe');
  const [{ AP }] = await consulta<any>('SELECT "PER_Primer_Apellido" AP FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(quien) });
  const nArea = await area(SEDES.A);
  const [{ AN }] = await consulta<any>('SELECT "ARE_Nombre" AN FROM "INV_AREA" WHERE "ARE_Area" = :a', { a: nArea });
  const p = await abrir(browser, 'qa_tecnico_norte');

  await irA(p, '/operaciones/movimientos');
  await p.getByRole('button', { name: 'Préstamo o transferencia' }).click();
  const d = p.getByRole('dialog', { name: 'Registrar asignación' });
  await buscarYElegir(p, d.getByRole('combobox', { name: /^Seleccione un activo/ }), a.ACT_Codigo_Interno);
  await buscarYElegir(p, d.getByRole('combobox', { name: /^Seleccione una persona/ }), AP);
  await buscarYElegir(p, d.getByRole('combobox', { name: /^Seleccione un área/ }), AN);
  const tipo = d.getByRole('combobox', { name: /^Tipo de movimiento/ });
  if (!(await tipo.inputValue())) { await tipo.click(); await p.getByRole('option', { name: /^Asignación/ }).first().click(); }
  await primeraOpcion(p, d.getByRole('combobox', { name: /Motivo/ }).first());
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(p.getByText(`${a.ACT_Codigo_Interno} quedó asignado a`, { exact: false })).toBeVisible();
  await p.getByRole('dialog').last().getByRole('button', { name: 'Cerrar' }).click();
  expect(await cuenta('SELECT COUNT(*) V FROM "INV_MOVIMIENTO" WHERE "ACT_Activo" = :a AND "PER_Persona" = :p AND "MOV_Fecha_Devolucion" IS NULL',
    { a: hex(a.ACT_Activo), p: hex(quien) })).toBe(1);

  // Ticket: el equipo falla.
  await irA(p, '/mantenimiento');
  await p.getByRole('button', { name: 'Nuevo ticket' }).click();
  const m = p.getByRole('dialog', { name: 'Registrar mantenimiento' });
  await buscarYElegir(p, m.getByRole('combobox', { name: /^Activo a reparar/ }), a.ACT_Codigo_Interno);
  const solicitante = m.getByRole('combobox', { name: /^Solicitante/ });
  if (!(await solicitante.inputValue())) await buscarYElegir(p, solicitante, AP);
  const servicio = m.getByRole('combobox', { name: /^Tipo de servicio/ });
  if (!((await servicio.textContent()) ?? '').trim().replace('​', '')) await primeraOpcion(p, servicio);
  await primeraOpcion(p, m.getByRole('combobox', { name: /^Tipo de falla/ }));
  await m.getByLabel('Detalle de la falla').fill('No enciende al presionar el botón');
  // La sugerencia mueve el botón al aparecer: se espera para no pulsar mientras se desplaza.
  await expect(m.getByText('Sugerido: custodio actual')).toBeVisible();
  await m.getByRole('button', { name: 'Guardar' }).click();
  await expect(m).toHaveCount(0);
  const ticket = p.getByRole('row').filter({ hasText: a.ACT_Codigo_Interno });
  await expect(ticket).toContainText('En proceso');
  await ticket.getByRole('button', { name: 'Ver detalle' }).click();
  const t = p.getByRole('dialog', { name: /Detalle del ticket/ });
  await t.getByRole('button', { name: 'Agregar acción' }).click();
  await primeraOpcion(p, t.getByRole('combobox', { name: /^Acción/ }));
  await t.getByLabel('Detalle (opcional)').fill('Cambio de fuente de poder');
  // El técnico no ve costos: ni los anota ni los ve en el ticket.
  await expect(t.getByLabel('Costo', { exact: true })).toHaveCount(0);
  await t.getByRole('button', { name: 'Guardar' }).click();
  await expect(t.getByText('Cambio de fuente de poder', { exact: false })).toBeVisible();
  await expect(t.getByText('Costo total')).toHaveCount(0);
  // TI, que sí ve costos, anota lo que costó la fuente; el técnico cierra y el total es la suma de lo anotado.
  const [fila] = await consulta<any>('SELECT "MAN_Mantenimiento" ID FROM "INV_MANTENIMIENTO" WHERE "ACT_Activo" = :a AND "MAN_Fecha_Cierre" IS NULL', { a: hex(a.ACT_Activo) });
  const adminTi = await sesionApi('qa_admin_ti');
  const pieza = await adminTi.ctx.post(`/api/v1/mantenimiento/${String(fila.ID).toLowerCase()}/detalles`, { data: { DMA_Accion_Realizada: 'Fuente de poder 500 W', DMA_Costo_Item: 35.5 } });
  expect(pieza.status(), await pieza.text()).toBe(201);
  await t.getByRole('button', { name: 'Cerrar ticket' }).click();
  await expect(t.getByLabel(/^Costo total/)).toHaveCount(0);
  await t.getByRole('button', { name: 'Confirmar cierre' }).click();
  await expect.poll(() => cuenta('SELECT COUNT(*) V FROM "INV_MANTENIMIENTO" WHERE "ACT_Activo" = :a AND "MAN_Fecha_Cierre" IS NOT NULL', { a: hex(a.ACT_Activo) })).toBe(1);
  expect(await cuenta('SELECT "MAN_Costo_Total" V FROM "INV_MANTENIMIENTO" WHERE "ACT_Activo" = :a', { a: hex(a.ACT_Activo) })).toBe(35.5);

  // Devolución desde la lista de activos.
  await irA(p, `/activos?q=${a.ACT_Codigo_Interno}`);
  await p.getByRole('button', { name: `Acciones de ${a.ACT_Codigo_Interno}` }).click();
  await p.getByRole('menuitem', { name: 'Devolver' }).click();
  // La devolución de uno es la misma que la de varios: motivo, dónde queda y en qué estado llega.
  const dev = p.getByRole('dialog', { name: 'Devolver 1 equipo a bodega' });
  await expect(dev.getByText(a.ACT_Codigo_Interno)).toBeVisible();
  const motivo = dev.getByRole('combobox', { name: /^Motivo/ });
  if (!(await motivo.inputValue())) await primeraOpcion(p, motivo);
  const donde = dev.getByRole('combobox', { name: /^Bodega donde queda/ });
  if (!(await donde.inputValue())) await primeraOpcion(p, donde);
  await dev.getByLabel('En buen estado').check();
  await dev.getByRole('button', { name: 'Devolver 1 equipo' }).click();
  await expect(p.getByText('Se devolvió 1 equipo.')).toBeVisible();
  expect(await cuenta('SELECT COUNT(*) V FROM "INV_MOVIMIENTO" WHERE "ACT_Activo" = :a AND "MOV_Fecha_Devolucion" IS NULL', { a: hex(a.ACT_Activo) })).toBe(0);
  await p.context().close();
});

test('TI entrega un equipo de Guatemala a alguien de otro país: elige el precio (sin cargo) y queda en su valor contable', async ({ browser }) => {
  const ti: Sesion = await sesionApi('qa_jefe_ti');
  const s = sufijo();
  const uno = async (sql: string, b: Record<string, unknown> = {}): Promise<number> => Number((await consulta<any>(sql, b))[0]?.V);
  let pais = await uno('SELECT MIN("PAI_Pais") V FROM "INV_PAIS" WHERE UPPER("PAI_Codigo_ISO") = \'PE\'');
  if (!pais) {
    const r = await ti.ctx.post('/api/v1/geo/paises', { data: { PAI_Nombre: 'Perú', PAI_Codigo_ISO: 'PE', PAI_Moneda: 'PEN' } });
    expect(r.status(), await r.text()).toBe(201);
    pais = (await r.json()).PAI_Pais;
  }
  const est = await (await ti.ctx.post('/api/v1/geo/estados', { data: { EST_Nombre: `Lima ${s}`, PAI_Pais: pais } })).json();
  const mun = await (await ti.ctx.post('/api/v1/geo/municipios', { data: { MUN_Nombre: `Miraflores ${s}`, EST_Estado: est.EST_Estado } })).json();
  const lima = (await (await ti.ctx.post('/api/v1/geo/sedes', { data: { SED_Nombre: `QA Lima ${s}`, MUN_Municipio: mun.MUN_Municipio } })).json()).SED_Sede;
  const nArea = await area(lima);
  const [{ AN }] = await consulta<any>('SELECT "ARE_Nombre" AN FROM "INV_AREA" WHERE "ARE_Area" = :a', { a: nArea });
  const quien = await persona(lima, 'Limeña');
  const [{ AP }] = await consulta<any>('SELECT "PER_Primer_Apellido" AP FROM "INV_PERSONA" WHERE "PER_Persona" = :p', { p: hex(quien) });
  const cat = await tipoYModelo();
  const a = await altaApi(ti, cat.modelo, cat.tipo, { ACT_Costo: 1650, ACT_Moneda: 'USD' });
  const p = await abrir(browser, 'qa_admin_ti');

  await irA(p, '/operaciones/movimientos');
  await p.getByRole('button', { name: 'Préstamo o transferencia' }).click();
  const d = p.getByRole('dialog', { name: 'Registrar asignación' });
  await buscarYElegir(p, d.getByRole('combobox', { name: /^Seleccione un activo/ }), a.ACT_Codigo_Interno);
  await buscarYElegir(p, d.getByRole('combobox', { name: /^Seleccione una persona/ }), AP);
  await buscarYElegir(p, d.getByRole('combobox', { name: /^Seleccione un área/ }), AN);
  const tipo = d.getByRole('combobox', { name: /^Tipo de movimiento/ });
  if (!(await tipo.inputValue())) { await tipo.click(); await p.getByRole('option', { name: /^Asignación/ }).first().click(); }
  await primeraOpcion(p, d.getByRole('combobox', { name: /Motivo/ }).first());
  // El área es de otro país: el equipo cambia de dueño y sin precio no se guarda.
  await expect(d.getByText(/sede de otro país: el equipo cambia de dueño/)).toBeVisible();
  await expect(d.getByRole('button', { name: 'Guardar' })).toBeDisabled();
  await d.getByRole('combobox', { name: new RegExp(`^Precio acordado de ${a.ACT_Codigo_Interno}`) }).click();
  await expect(p.getByRole('option', { name: /^Costo de compra: .*1,650\.00/ })).toBeVisible();
  await p.getByRole('option', { name: 'Sin cargo (donación)' }).click();
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(p.getByText(`${a.ACT_Codigo_Interno} quedó asignado a`, { exact: false })).toBeVisible();
  await p.getByRole('dialog').last().getByRole('button', { name: 'Cerrar' }).click();

  const [precio] = await consulta<any>('SELECT FAT_PRICE_BASIS B, FAT_AGREED_PRICE P, FAT_SED_TO T FROM FIN_ASSET_TRANSFER WHERE FAT_ACT_ASSET = :a', { a: hex(a.ACT_Activo) });
  expect([precio.B, Number(precio.P), Number(precio.T)]).toEqual(['NO_CHARGE', 0, lima]);
  await irA(p, `/activos/${a.ACT_Codigo_Interno}`);
  await p.getByRole('tab', { name: 'Valor contable' }).click();
  await expect(p.getByRole('row').filter({ hasText: `QA Lima ${s}` }).filter({ hasText: 'Sin cargo (donación)' })).toBeVisible();
  await p.context().close();
});

test('consumibles: TI registra uno; el técnico da entradas y salidas; TI ajusta por conteo; historial', async ({ browser }) => {
  const nombre = `Cable ${letras(sufijo())}`;
  // Dar de alta el artículo y corregir existencias es de TI (ADMIN_TI); el técnico solo mueve stock.
  const admin = await abrir(browser, 'qa_admin_ti');
  await irA(admin, '/consumibles');
  await admin.getByRole('button', { name: 'Nuevo', exact: true }).click();
  const d = admin.getByRole('dialog', { name: 'Nuevo consumible' });
  await d.getByLabel(/^Nombre/).fill(nombre);
  await primeraOpcion(admin, d.getByRole('combobox', { name: /^Unidad/ }));
  const sede = d.getByRole('combobox', { name: /^Sede \(bodega\)/ });
  if (await sede.count() && await sede.isEnabled()) { await sede.click(); await admin.getByRole('option', { name: /QA Sede Norte/ }).first().click(); }
  await d.getByLabel(/^Existencia mínima/).first().fill('3');
  await d.getByLabel(/^Existencia inicial/).fill('10');
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);

  const mover = async (p: Page, accion: string, campo: string, cantidad: string, motivo?: string): Promise<void> => {
    await irA(p, '/consumibles');
    await p.getByRole('textbox', { name: /buscar/i }).first().fill(nombre);
    await p.getByRole('row').filter({ hasText: nombre }).getByRole('button', { name: accion }).click();
    const m = p.getByRole('dialog', { name: accion });
    await m.getByLabel(new RegExp(`^${campo}`)).fill(cantidad);
    if (motivo) await m.getByLabel(/^Motivo/).fill(motivo);
    await m.getByRole('button', { name: 'Guardar' }).click();
    await expect(m).toHaveCount(0);
  };
  const stock = (): Promise<number> => cuenta('SELECT "CON_Stock_Actual" V FROM "INV_CONSUMIBLE" WHERE "CON_Nombre" = :n', { n: nombre });
  const p = await abrir(browser, 'qa_tecnico_norte');
  await irA(p, '/consumibles');
  await expect(p.getByRole('button', { name: 'Nuevo', exact: true }), 'el técnico no da de alta artículos').toHaveCount(0);
  await mover(p, 'Registrar entrada', 'Cantidad', '5', 'Compra menor');
  expect(await stock()).toBe(15);
  await mover(p, 'Registrar salida', 'Cantidad', '4', 'Entrega a un puesto');
  expect(await stock()).toBe(11);
  // Más de lo que hay no sale.
  const fila = p.getByRole('row').filter({ hasText: nombre });
  await fila.getByRole('button', { name: 'Registrar salida' }).click();
  const x = p.getByRole('dialog', { name: 'Registrar salida' });
  await x.getByLabel(/^Cantidad/).fill('500');
  // Sin persona ni equipo, la salida pide motivo antes de ir al servidor.
  await x.getByRole('button', { name: 'Guardar' }).click();
  await expect(x.getByText(/Escriba por qué sale/)).toBeVisible();
  await x.getByLabel(/^Motivo/).fill('Uso en taller');
  await x.getByRole('button', { name: 'Guardar' }).click();
  await expect(p.getByText('No hay existencias suficientes para registrar esta salida.').first()).toBeVisible();
  await expect(x).toBeVisible();
  await x.getByRole('button', { name: 'Cancelar' }).click();
  expect(await stock()).toBe(11);
  await expect(fila.getByRole('button', { name: 'Ajustar por conteo físico' }), 'el ajuste es de TI').toHaveCount(0);
  // El ajuste por conteo lleva doble firma: lo pide un administrador de TI y lo aprueba otro.
  await mover(admin, 'Ajustar por conteo físico', 'Existencia contada', '9', 'Conteo de fin de mes');
  await expect(admin.getByText('El ajuste quedó pendiente de aprobación de otra persona autorizada.').first()).toBeVisible();
  expect(await stock(), 'sin aprobar no cambia').toBe(11);
  const otro = await abrir(browser, 'qa_jefe_ti');
  await irA(otro, '/aprobaciones');
  const solicitud = otro.getByRole('row').filter({ hasText: nombre });
  await solicitud.getByRole('button', { name: 'Aprobar' }).click();
  const ok = otro.getByRole('dialog', { name: 'Aprobar solicitud' });
  await ok.getByRole('button', { name: 'Aprobar' }).click();
  await expect(ok).toHaveCount(0);
  await expect.poll(stock).toBe(9);
  await otro.context().close();
  await irA(p, '/consumibles');
  await p.getByRole('textbox', { name: /buscar/i }).first().fill(nombre);
  await fila.getByRole('button', { name: 'Historial' }).click();
  await expect(p.getByRole('dialog').last().getByText('Conteo de fin de mes', { exact: false })).toBeVisible();
  await admin.context().close();
  await p.context().close();
});

test('red y extensiones: rango, interfaz del equipo, extensión; editar y quitar', async ({ browser }) => {
  const ti = await sesionApi('qa_jefe_ti');
  const cat = await tipoYModelo();
  const a = await altaApi(ti, cat.modelo, cat.tipo);
  const n = parseInt(sufijo().slice(0, 2), 16);
  const nombre = `Oficinas ${sufijo()}`;
  const p = await abrir(browser, 'qa_jefe_ti');
  await irA(p, '/red');
  await p.getByRole('tab', { name: 'Rangos' }).click();
  await p.getByRole('button', { name: 'Agregar rango' }).click();
  const r = p.getByRole('dialog', { name: 'Agregar rango' });
  const sedeDe = async (d: Locator): Promise<void> => {
    const c = d.getByRole('combobox', { name: /^Sede/ });
    if (await c.isEnabled()) { await c.click(); await p.getByRole('option', { name: /QA Sede Norte/ }).first().click(); }
  };
  await sedeDe(r);
  await r.getByLabel(/^Nombre/).fill(nombre);
  await r.getByLabel(/^Rango/).fill(`10.77.${n}.0/24`);
  await r.getByLabel(/^VLAN/).fill('120');
  await r.getByRole('button', { name: 'Guardar' }).click();
  await expect(r).toHaveCount(0);
  const fila = p.getByRole('row').filter({ hasText: nombre });
  await expect(fila).toContainText(`10.77.${n}.0/24`);
  await fila.getByRole('button', { name: 'Editar' }).click();
  const e = p.getByRole('dialog', { name: 'Editar rango' });
  await e.getByLabel(/^VLAN/).fill('130');
  await e.getByRole('button', { name: 'Guardar' }).click();
  await expect(fila).toContainText('130');

  // La interfaz se registra en la ficha del equipo; una IP ajena a los rangos se avisa.
  await irA(p, `/activos/${a.ACT_Codigo_Interno}`);
  await p.getByRole('button', { name: 'Agregar interfaz' }).click();
  const i = p.getByRole('dialog', { name: 'Agregar interfaz de red' });
  const mac = `02:AA:${sufijo().match(/../g)!.join(':')}`.toUpperCase();
  await i.getByLabel(/^Dirección MAC/).fill(mac);
  const modo = i.getByRole('combobox', { name: /^Cómo obtiene la IP/ });
  await modo.click();
  await p.getByRole('option', { name: /fija|estática/i }).first().click();
  await i.getByLabel(/^Dirección IP/).fill(`10.77.${n}.25`);
  await i.getByRole('button', { name: 'Guardar' }).click();
  await expect(i).toHaveCount(0);
  await irA(p, '/red');
  await p.getByRole('textbox', { name: /Buscar por IP/ }).fill(`10.77.${n}.25`);
  await expect(p.getByRole('row').filter({ hasText: a.ACT_Codigo_Interno })).toBeVisible();

  await irA(p, '/extensiones');
  await p.getByRole('button', { name: 'Agregar extensión' }).click();
  const x = p.getByRole('dialog', { name: 'Agregar extensión' });
  await sedeDe(x);
  const numero = String(1000000 + parseInt(sufijo().slice(0, 5), 16));
  await x.getByLabel(/^Extensión/).fill(numero);
  await x.getByLabel(/^Puesto/).fill('Recepción QA');
  await x.getByRole('button', { name: 'Guardar' }).click();
  await expect(x).toHaveCount(0);
  await p.getByRole('textbox', { name: /Buscar por número/ }).fill(numero);
  const ext = p.getByRole('row').filter({ hasText: numero });
  await ext.getByRole('button', { name: 'Editar' }).click();
  const ee = p.getByRole('dialog', { name: 'Editar extensión' });
  await ee.getByLabel(/^Puesto/).fill('Jefatura QA');
  await ee.getByRole('button', { name: 'Guardar' }).click();
  await expect(ext).toContainText('Jefatura QA');
  await ext.getByRole('button', { name: 'Desactivar' }).click();
  await confirmar(p, /^(Desactivar|Confirmar)$/);
  await expect(ext).toHaveCount(0);

  await irA(p, '/red');
  await p.getByRole('tab', { name: 'Rangos' }).click();
  await fila.getByRole('button', { name: 'Eliminar' }).click();
  await confirmar(p, /Eliminar|Confirmar/);
  await expect(fila).toHaveCount(0);
  await p.context().close();
});

test('Compras: proveedor nuevo, el mismo nombre se rechaza, se corrige y se quita', async ({ browser }) => {
  const nombre = `Proveedor ${letras(sufijo())}`;
  const p = await abrir(browser, 'qa_compras_norte');
  await irA(p, '/compras/proveedores');
  const crear = async (): Promise<Locator> => {
    await p.getByRole('button', { name: 'Nuevo proveedor' }).click();
    const d = p.getByRole('dialog', { name: 'Nuevo proveedor' });
    await d.getByRole('textbox').first().fill(nombre);
    await d.getByRole('button', { name: 'Guardar' }).click();
    return d;
  };
  await expect(await crear()).toHaveCount(0);
  const repetido = await crear();
  await expect(p.getByText('Ya existe un proveedor con ese nombre.').first()).toBeVisible();
  await repetido.getByRole('button', { name: 'Cancelar' }).click();
  // Con muchos proveedores registrados, se busca por su nombre.
  await p.getByRole('textbox', { name: 'Buscar' }).fill(nombre);
  const fila = p.getByRole('row').filter({ hasText: nombre });
  await fila.getByRole('button', { name: /^Editar/ }).click();
  const e = p.getByRole('dialog', { name: 'Editar' });
  await e.getByLabel('Contacto', { exact: true }).fill('Lucía Pérez');
  await e.getByRole('button', { name: 'Guardar' }).click();
  await expect(fila).toContainText('Lucía Pérez');
  // Compras corrige y une duplicados; quitar un proveedor es de TI.
  await expect(fila.getByRole('button', { name: /^Eliminar/ })).toHaveCount(0);
  await p.context().close();
  const ti = await abrir(browser, 'qa_admin_ti');
  await irA(ti, '/compras/proveedores');
  await ti.getByRole('textbox', { name: 'Buscar' }).fill(nombre);
  const suya = ti.getByRole('row').filter({ hasText: nombre });
  await suya.getByRole('button', { name: /^Eliminar/ }).click();
  await confirmar(ti, /^(Eliminar|Confirmar)$/);
  await expect(suya).toHaveCount(0);
  await ti.context().close();
});

test('TI: software con licencia, y una marca desde el centro de catálogos', async ({ browser }) => {
  const s = letras(sufijo());
  const p = await abrir(browser, 'qa_jefe_ti');
  await irA(p, '/software');
  await p.getByRole('button', { name: 'Nuevo software' }).click();
  const d = p.getByRole('dialog', { name: 'Registrar software' });
  await d.getByLabel(/^Nombre/).fill(`Editor ${s}`);
  await primeraOpcion(p, d.getByRole('combobox', { name: /^Fabricante/ }));
  await d.getByLabel(/^Versión/).fill('2026');
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);
  // Con muchos programas registrados, quien lo acaba de crear lo busca por su nombre.
  await p.getByRole('search', { name: 'Filtros' }).getByRole('textbox', { name: 'Buscar' }).fill(`Editor ${s}`);
  const fila = p.getByRole('row').filter({ hasText: `Editor ${s}` }).first();
  await fila.getByRole('button', { name: 'Agregar licencia' }).click();
  const l = p.getByRole('dialog', { name: `Agregar licencia para: Editor ${s}` });
  for (const c of [/^Modelo comercial/, /^Forma de activación/, /^Forma de conteo/]) {
    const campo = l.getByRole('combobox', { name: c });
    if (!(await campo.inputValue())) await primeraOpcion(p, campo);
  }
  const cupos = l.getByLabel(/^(Cantidad de cupos|Cupos)/).first();
  if (await cupos.isEditable()) await cupos.fill('5');
  await l.getByRole('button', { name: 'Guardar' }).click();
  await expect(l).toHaveCount(0);
  expect(await cuenta('SELECT COUNT(*) V FROM "INV_LICENCIA" L JOIN "INV_SOFTWARE" S ON S."SOF_Software" = L."SOF_Software" WHERE S."SOF_Nombre" = :n', { n: `Editor ${s}` })).toBe(1);

  await irA(p, '/config/catalogos?c=marcas');
  await p.getByLabel('Nuevo registro').fill(`Marca ${s}`);
  await p.getByRole('button', { name: 'Agregar', exact: true }).click();
  await expect.poll(() => cuenta('SELECT COUNT(*) V FROM "INV_MARCA" WHERE "MAR_Nombre" = :n', { n: `Marca ${s}` })).toBe(1);
  await p.context().close();
});

test('baja: se solicita, quien la pidió no la aprueba, otra persona la rechaza con motivo y el equipo sigue', async ({ browser }) => {
  const ti = await sesionApi('qa_jefe_ti');
  const cat = await tipoYModelo();
  const a = await altaApi(ti, cat.modelo, cat.tipo);
  const p = await abrir(browser, 'qa_jefe_ti');
  await irA(p, `/activos?q=${a.ACT_Codigo_Interno}`);
  await p.getByRole('button', { name: `Acciones de ${a.ACT_Codigo_Interno}` }).click();
  await p.getByRole('menuitem', { name: 'Dar de baja' }).click();
  const d = p.getByRole('dialog', { name: `Dar de baja ${a.ACT_Codigo_Interno}` });
  for (const c of [/^Motivo/, /^Destino/]) {
    const campo = d.getByRole('combobox', { name: c });
    if (!(await campo.inputValue())) await primeraOpcion(p, campo);
  }
  await d.getByLabel(/^Observación|^Explique/).first().fill('Daño sin reparación posible');
  await d.getByRole('button', { name: 'Solicitar baja' }).click();
  await expect(d).toHaveCount(0);
  await irA(p, '/aprobaciones');
  const propia = p.getByRole('row').filter({ hasText: a.ACT_Codigo_Interno });
  await expect(propia).toContainText('Solicitud propia: la aprueba otra persona.');
  await expect(propia.getByRole('button', { name: 'Aprobar' })).toHaveCount(0);
  await p.context().close();

  const q = await abrir(browser, 'qa_admin_ti');
  await irA(q, '/aprobaciones');
  await q.getByRole('row').filter({ hasText: a.ACT_Codigo_Interno }).getByRole('button', { name: 'Rechazar' }).click();
  const r = q.getByRole('dialog', { name: 'Rechazar solicitud' });
  await r.getByLabel(/^Motivo del rechazo/).fill('Se puede reparar con garantía');
  await r.getByRole('button', { name: 'Rechazar' }).click();
  await expect(r).toHaveCount(0);
  expect(await cuenta('SELECT COUNT(*) V FROM "INV_ACTIVO" A JOIN "INV_ESTADO_OPERATIVO" E ON E."EOP_Estado_Operativo" = A."EOP_Estado_Operativo" '
    + 'WHERE A."ACT_Activo" = :a AND E."EOP_Nombre" = \'En Bodega\'', { a: hex(a.ACT_Activo) })).toBe(1);
  await q.context().close();
});

test('quien solo consulta: ve activos y fichas, y ninguna pantalla le ofrece cambiar nada', async ({ browser }) => {
  const ti = await sesionApi('qa_jefe_ti');
  const cat = await tipoYModelo();
  const a = await altaApi(ti, cat.modelo, cat.tipo);
  const p = await abrir(browser, 'qa_consulta_norte');
  await irA(p, `/activos?q=${a.ACT_Codigo_Interno}`);
  const fila = p.getByRole('row').filter({ hasText: a.ACT_Codigo_Interno });
  await expect(fila).toBeVisible();
  await expect(p.getByRole('button', { name: 'Nuevo activo' })).toHaveCount(0);
  await expect(p.getByRole('checkbox', { name: `Seleccionar activo ${a.ACT_Codigo_Interno}` })).toHaveCount(0);
  await irA(p, `/activos/${a.ACT_Codigo_Interno}`);
  await expect(p.getByText(a.ACT_Codigo_Interno).first()).toBeVisible();
  for (const accion of ['Dar de baja', 'Asignar', 'Transferir', 'Abrir ticket', 'Agregar interfaz', 'Intercambiar hostname']) {
    await expect.soft(p.getByRole('button', { name: accion, exact: true }), accion).toHaveCount(0);
  }
  await p.context().close();
});

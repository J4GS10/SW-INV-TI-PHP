/*
 * Datos de muestra para probar la instalación aislada como si fuera producción: pocos, ordenados y con sentido.
 * Una empresa con oficinas en Guatemala y en Lima; cinco de cada cosa (departamentos, cargos, personas,
 * proveedores, equipos y consumibles) y las operaciones de todos los días: asignar, instalar en un área,
 * reparar, entregar consumibles y pasar equipos a otro país con el precio acordado.
 *
 * Todo pasa por la API, con las reglas, el kardex y la auditoría de siempre. Si los datos ya están (REUSAR=SI),
 * no se repiten.
 *
 *   AISLADO=SI MANTENER=SI bash herramientas/qa/e2e.sh --project=muestra
 */
import { expect, test, type APIRequestContext } from '@playwright/test';
import { consulta, sesionApi } from '../soporte';
import { estado, tipoMovimiento } from '../datos';

const DOMINIO = 'muestra.inventario.local';

let api: APIRequestContext;

async function crear<T = Record<string, unknown>>(ruta: string, datos: Record<string, unknown>, esperado = 201): Promise<T> {
  const r = await api.post(`/api/v1${ruta}`, { data: datos });
  expect(r.status(), `${ruta}: ${await r.text()}`).toBe(esperado);
  return r.json() as Promise<T>;
}

async function uno(sql: string, binds: Record<string, unknown> = {}): Promise<number | null> {
  const filas = await consulta<{ V: number | null }>(sql, binds);
  return filas[0]?.V == null ? null : Number(filas[0].V);
}

/** País por su código ISO; si no está, se crea con su moneda. */
async function pais(nombre: string, iso: string, moneda: string): Promise<number> {
  return (await uno('SELECT MIN("PAI_Pais") V FROM "INV_PAIS" WHERE "PAI_Codigo_ISO" = :i', { i: iso }))
    ?? (await crear<{ PAI_Pais: number }>('/geo/paises', { PAI_Nombre: nombre, PAI_Codigo_ISO: iso, PAI_Moneda: moneda })).PAI_Pais;
}

/** Sede con su departamento (estado) y municipio. */
async function sede(paisId: number, estadoNombre: string, municipio: string, nombre: string): Promise<number> {
  const est = (await uno('SELECT MIN("EST_Estado") V FROM "INV_ESTADO" WHERE "PAI_Pais" = :p AND "EST_Nombre" = :n', { p: paisId, n: estadoNombre }))
    ?? (await crear<{ EST_Estado: number }>('/geo/estados', { EST_Nombre: estadoNombre, PAI_Pais: paisId })).EST_Estado;
  const mun = (await uno('SELECT MIN("MUN_Municipio") V FROM "INV_MUNICIPIO" WHERE "EST_Estado" = :e AND "MUN_Nombre" = :n', { e: est, n: municipio }))
    ?? (await crear<{ MUN_Municipio: number }>('/geo/municipios', { MUN_Nombre: municipio, EST_Estado: est })).MUN_Municipio;
  return (await crear<{ SED_Sede: number }>('/geo/sedes', { SED_Nombre: nombre, MUN_Municipio: mun })).SED_Sede;
}

/** Edificio y piso de una sede, con sus áreas (nombre → id). */
async function areas(sedeId: number, edificio: string, piso: string, nombres: string[]): Promise<Record<string, number>> {
  const edi = (await crear<{ EDI_Edificio: number }>('/geo/edificios', { EDI_Nombre: edificio, SED_Sede: sedeId })).EDI_Edificio;
  const niv = (await crear<{ NIV_Nivel: number }>('/geo/niveles', { NIV_Numero_Piso: piso, EDI_Edificio: edi })).NIV_Nivel;
  const ids: Record<string, number> = {};
  for (const n of nombres) {
    ids[n] = (await crear<{ ARE_Area: number }>('/geo/areas', { ARE_Nombre: n, ARE_Tipo_Acceso: 'PUBLICO', NIV_Nivel: niv })).ARE_Area;
  }
  return ids;
}

test('una empresa en Guatemala y Lima, con cinco de cada cosa', async () => {
  test.setTimeout(300_000);
  if (await uno('SELECT COUNT(*) V FROM "INV_PERSONA" WHERE "PER_Email_Corporativo" = :c', { c: `ana.morales@${DOMINIO}` })) {
    test.skip(true, 'Los datos de muestra ya están.');
  }
  api = (await sesionApi('qa_muestra_ti')).ctx;

  // --- Dónde: dos países, una sede en cada uno, sus áreas ---
  const gt = await pais('Guatemala', 'GT', 'GTQ');
  const pe = await pais('Perú', 'PE', 'PEN');
  const central = await sede(gt, 'Guatemala', 'Guatemala', 'Guatemala · Oficinas Centrales');
  const lima = await sede(pe, 'Lima', 'San Isidro', 'Lima · Oficina Comercial');
  const gtAreas = await areas(central, 'Torre Reforma', 'Piso 8', ['Tecnología', 'Contabilidad', 'Sala de reuniones 8A']);
  const peAreas = await areas(lima, 'Centro Empresarial Real', 'Piso 3', ['Comercial Lima']);

  // --- Quién: cinco departamentos, cinco cargos, cinco personas ---
  const dep: Record<string, number> = {};
  for (const [nombre, centro] of [['Tecnología', 'CC-100'], ['Contabilidad', 'CC-200'], ['Ventas', 'CC-300'], ['Recursos Humanos', 'CC-400'], ['Operaciones', 'CC-500']]) {
    dep[nombre] = (await crear<{ DEP_Departamento: number }>('/org/departamentos', { DEP_Nombre: nombre, DEP_Codigo_Costos: centro })).DEP_Departamento;
  }
  const car: Record<string, number> = {};
  for (const [nombre, jefatura] of [['Gerente de Tecnología', true], ['Analista de Soporte', false], ['Contadora General', false],
    ['Ejecutivo de Ventas', false], ['Ejecutiva Comercial', false]] as const) {
    car[nombre] = (await crear<{ CAR_Cargo: number }>('/org/cargos', { CAR_Nombre: nombre, CAR_Es_Jefatura: jefatura })).CAR_Cargo;
  }
  const persona = async (nombre: string, apellido: string, correo: string, sedeId: number, d: string, c: string): Promise<string> =>
    (await crear<{ PER_Persona: string }>('/org/personas', { PER_Primer_Nombre: nombre, PER_Primer_Apellido: apellido, SED_Sede: sedeId,
      PER_Email_Corporativo: `${correo}@${DOMINIO}`, DEP_Departamento: dep[d], CAR_Cargo: car[c] })).PER_Persona;
  const ana = await persona('Ana Lucía', 'Morales', 'ana.morales', central, 'Tecnología', 'Gerente de Tecnología');
  const carlos = await persona('Carlos', 'Méndez', 'carlos.mendez', central, 'Tecnología', 'Analista de Soporte');
  const sofia = await persona('Sofía', 'Herrera', 'sofia.herrera', central, 'Contabilidad', 'Contadora General');
  const diego = await persona('Diego', 'Ramírez', 'diego.ramirez', central, 'Ventas', 'Ejecutivo de Ventas');
  const valeria = await persona('Valeria', 'Quispe', 'valeria.quispe', lima, 'Ventas', 'Ejecutiva Comercial');

  // --- A quién se compra: cinco proveedores ---
  // NIT de Guatemala con su dígito verificador; el proveedor de Perú lleva su RUC.
  for (const [nombre, nit, contacto, correo, paisTel] of [
    ['Soluciones Informáticas del Istmo, S.A.', '4587123-K', 'Luis Pérez', 'ventas@istmo.example'],
    ['Distribuidora Andina de Tecnología S.A.C.', '20512345678', 'Rosa Huamán', 'pedidos@andina.example', 'PE'],
    ['Suministros de Oficina La Reforma', '7712345-K', 'Marta López', 'info@lareforma.example'],
    ['Redes y Energía Centroamérica', '3321456-5', 'Jorge Castillo', 'soporte@redesca.example'],
    ['Servicio Técnico Integral, S.A.', '9988776-2', 'Andrea Ruiz', 'taller@stintegral.example'],
  ]) {
    await crear('/compras/proveedores', { PRV_Nombre: nombre, PRV_Identificacion_Fiscal: nit, PRV_Contacto: contacto, PRV_Email: correo,
      ...(paisTel ? { PRV_Telefono_Pais: paisTel } : {}) });
  }

  // El mismo proveedor escrito de otra forma, como pasa al registrarlo dos personas: queda para unirlo en Calidad de datos.
  const repetido = await api.post('/api/v1/compras/proveedores', { headers: { 'X-Confirm-Similar': '1' }, data: { PRV_Nombre: 'Soluciones Informáticas del Istmo' } });
  expect(repetido.status(), await repetido.text()).toBe(201);

  // --- Qué: tipos, marcas y modelos reales; cinco equipos ---
  // Cada tipo con su categoría contable de Guatemala: así se deprecia y el valor neto de un traslado es el real.
  const categorias = await (await api.get('/api/v1/accounting/categories')).json() as { id: number; code: string; country: string }[];
  const categoria = (codigo: string): number | undefined => (categorias.find((c) => c.country === 'GT' && c.code === codigo)
    ?? categorias.find((c) => c.country === 'GT' && c.code === 'GT_COMPUTO'))?.id;
  expect(categoria('GT_COMPUTO'), 'La categoría de cómputo de Guatemala viene sembrada').toBeTruthy();
  const tipo = async (nombre: string, prefijo: string, clase: string, cat: string): Promise<number> =>
    (await crear<{ TAC_Tipo_Activo: number }>('/cat/tipos-activo', { TAC_Nombre: nombre, TAC_Prefijo: prefijo, TAC_Clase: clase, TAC_Aplica_Depreciacion: true,
      FAC_ASSET_CATEGORY: categoria(cat) })).TAC_Tipo_Activo;
  const laptop = await tipo('Laptop', 'LAP', 'COMPUTO', 'GT_COMPUTO');
  const monitor = await tipo('Monitor', 'MON', 'PERIFERICO', 'GT_COMPUTO');
  const impresora = await tipo('Impresora multifuncional', 'IMP', 'IMPRESION', 'GT_COMPUTO');
  const marca: Record<string, number> = {};
  for (const m of ['Dell', 'Lenovo', 'HP']) marca[m] = (await crear<{ MAR_Marca: number }>('/cat/marcas', { MAR_Nombre: m })).MAR_Marca;
  const modelo = async (nombre: string, m: string, t: number): Promise<number> =>
    (await crear<{ MOD_Modelo: number }>('/cat/modelos', { MOD_Nombre: nombre, MAR_Marca: marca[m], TAC_Tipo_Activo: t })).MOD_Modelo;
  const bodega = await estado('En Bodega');
  const alta = async (mod: number, t: number, serie: string, compra: string, costo: number, hostname?: string): Promise<{ ACT_Activo: string; ACT_Codigo_Interno: string }> =>
    crear('/core/activos', { MOD_Modelo: mod, TAC_Tipo_Activo: t, ACT_Serie_Fabricante: serie, ACT_Fecha_Compra: compra, ACT_Costo: costo, ACT_Moneda: 'GTQ',
      EOP_Estado_Operativo: bodega, SED_Sede: central, ...(hostname ? { ACT_Hostname: hostname } : {}) });
  const latitude = await alta(await modelo('Latitude 5440', 'Dell', laptop), laptop, 'DL5440-7H2K9Q3', '2025-03-10', 9800, 'GT-LAP-AMORALES');
  const thinkpad = await alta(await modelo('ThinkPad T14 Gen 4', 'Lenovo', laptop), laptop, 'PF4T14-0098812', '2024-08-15', 10500, 'GT-LAP-DRAMIREZ');
  const probook = await alta(await modelo('ProBook 450 G10', 'HP', laptop), laptop, '5CD3201XQ7', '2025-06-02', 8900, 'GT-LAP-CMENDEZ');
  const pantalla = await alta(await modelo('P2422H', 'Dell', monitor), monitor, 'CN0P2422H-55871', '2025-01-20', 1650);
  const mfp = await alta(await modelo('LaserJet Pro MFP 4103fdw', 'HP', impresora), impresora, 'PHBQK4103F', '2024-11-05', 4200);

  // --- El día a día ---
  const asignacion = await tipoMovimiento('Asignación');
  const asignar = (activo: string, persona: string, area: number, extra: Record<string, unknown> = {}) =>
    crear('/trazabilidad/movimientos', { ACT_Activo: activo, PER_Persona: persona, ARE_Area: area, TMO_Tipo_Movimiento: asignacion,
      MOV_Motivo: 'Equipo de trabajo', ...extra });
  await asignar(latitude.ACT_Activo, ana, gtAreas['Tecnología']);
  await asignar(probook.ACT_Activo, carlos, gtAreas['Tecnología']);
  await asignar(thinkpad.ACT_Activo, diego, gtAreas['Sala de reuniones 8A']);
  // La impresora es de uso general: se instala en Contabilidad, con Sofía como responsable.
  await crear('/trazabilidad/instalar-area', { ACT_Activo: mfp.ACT_Activo, ARE_Area: gtAreas['Contabilidad'], PER_Responsable: sofia,
    MOV_Motivo: 'Impresora del área de Contabilidad' }, 200);

  // Reparación: la batería de la laptop de Carlos no retiene carga; se cambia y se cierra con su costo.
  const tma = (await uno('SELECT MIN("TMA_Tipo_Mantenimiento") V FROM "INV_TIPO_MANTENIMIENTO"'))
    ?? (await crear<{ TMA_Tipo_Mantenimiento: number }>('/mantenimiento/tipos', { TMA_Nombre: 'Correctivo' })).TMA_Tipo_Mantenimiento;
  const ticket = await crear<{ MAN_Mantenimiento: number }>('/mantenimiento/', { ACT_Activo: probook.ACT_Activo, PER_Persona_Solicita: carlos,
    TMA_Tipo_Mantenimiento: tma, MAN_Descripcion_Falla: 'La batería no retiene carga', detalles: [{ DMA_Accion_Realizada: 'Cambio de batería original HP', DMA_Costo_Item: 650 }] });
  const cierre = await api.patch(`/api/v1/mantenimiento/${ticket.MAN_Mantenimiento}/cerrar`, { data: { MAN_Solucion: 'Batería reemplazada y calibrada', MAN_Moneda: 'GTQ' } });
  expect(cierre.status(), await cierre.text()).toBe(200);

  // Consumibles de la bodega de Guatemala: cinco artículos con su costo; uno ya se usó.
  const consumibles: Record<string, number> = {};
  for (const [nombre, minimo, cantidad, precio] of [['Tóner HP 149A', 2, 6, 520], ['Mouse inalámbrico Logitech M185', 3, 10, 95],
    ['Teclado USB en español', 2, 8, 120], ['Cable HDMI 2 m', 4, 12, 45], ['Pasta térmica 4 g', 2, 5, 60]] as const) {
    const c = await crear<{ CON_Consumible: number }>('/consumibles', { CON_Nombre: nombre, CON_Stock_Minimo: minimo, SED_Sede: central });
    await crear(`/consumibles/${c.CON_Consumible}/entrada`, { MOC_Cantidad: cantidad, MOC_Motivo: 'Existencia inicial', precio_unitario: precio });
    consumibles[nombre] = c.CON_Consumible;
  }
  await crear(`/consumibles/${consumibles['Tóner HP 149A']}/salida`, { MOC_Cantidad: 1, MOC_Motivo: 'Cambio de tóner de la impresora de Contabilidad' });

  // --- Entre países ---
  // Valeria, en Lima, recibe un monitor de Guatemala que la oficina central le regala.
  await asignar(pantalla.ACT_Activo, valeria, peAreas['Comercial Lima'], { transfer_price: { basis: 'NO_CHARGE' }, MOV_Motivo: 'Monitor para la oficina de Lima' });
  // Diego pasa a trabajar en Lima y se lleva su laptop: Guatemala la cobra a su valor neto (lo ya depreciado).
  const ficha = await (await api.get(`/api/v1/org/personas/${diego}`)).json();
  const cambio = await api.patch(`/api/v1/org/personas/${diego}/country-change`, { data: { site: lima, started_on: '2026-12-01', employee_code: 'PE-0107',
    area: peAreas['Comercial Lima'], transfer: [{ asset: thinkpad.ACT_Activo, basis: 'BOOK_VALUE' }], row_version: ficha.row_version } });
  expect(cambio.status(), await cambio.text()).toBe(200);

  // Lo que quedó por ordenar, como lo ve Compras: el proveedor repetido.
  const calidad = await (await (await sesionApi('qa_contabilidad')).ctx.get('/api/v1/data-quality')).json() as { duplicates: { kind: string; total: number }[] };
  expect(calidad.duplicates.filter((d) => d.total > 0)).toMatchObject([{ kind: 'supplier', total: 1 }]);
  // Lo que quedó: los dos traslados con su precio y dos equipos en Lima.
  expect(await uno('SELECT COUNT(*) V FROM FIN_ASSET_TRANSFER')).toBe(2);
  expect(await uno("SELECT COUNT(*) V FROM FIN_ASSET_TRANSFER WHERE FAT_PRICE_BASIS = 'BOOK_VALUE' AND FAT_AGREED_PRICE < FAT_ACQUISITION_COST"),
    'Laptop de 2024: su valor neto ya es menor que su costo').toBe(1);
  expect(await uno('SELECT COUNT(*) V FROM "INV_ACTIVO" WHERE "SED_Sede" = :s', { s: lima })).toBe(2);
});

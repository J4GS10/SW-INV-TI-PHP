/*
 * CRUD de todos los catálogos y maestros, por la API y con el rol que los lleva. Para cada uno, el mismo ciclo:
 * crear -> aparece en la lista -> repetido o vacío se rechaza -> editar con su versión -> editar con una versión
 * vieja responde 412 y no pisa nada -> CONSULTA no escribe (403) -> quitar -> ya no está vigente.
 */
import { test, expect } from '@playwright/test';
import { SEDES, sesionApi, sufijo, type Sesion } from '../soporte';

let ti: Sesion;
let consulta: Sesion;
const letras = (t: string): string => t.replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);
const s = letras(sufijo());

interface Caso {
  ruta: string;
  id: string;
  nombre: string;
  datos: Record<string, unknown>;
  /** Sin borrado (p. ej. se desactiva con un campo). */
  sinBorrar?: boolean;
  /** Los nombres repetidos se admiten (p. ej. un área llamada igual en otro piso). */
  admiteRepetido?: boolean;
  /** La lista es de un padre (los estados de un país…): la API exige su filtro. */
  filtro?: string;
}

// Lo que cada caso deja creado, para los que cuelgan de otro (el estado de un país, el nivel de un edificio…).
const hechos: Record<string, number> = {};
// El código ISO es único y una corrida cortada deja su país: se usa uno libre.
let iso = 'ZZ';
const casos: [string, () => Caso][] = [
  ['país', () => ({ ruta: '/geo/paises', id: 'PAI_Pais', nombre: 'PAI_Nombre', datos: { PAI_Nombre: `País ${s}`, PAI_Codigo_ISO: iso } })],
  ['estado', () => ({ ruta: '/geo/estados', filtro: `pais_id=${hechos['país']}`, id: 'EST_Estado', nombre: 'EST_Nombre', datos: { EST_Nombre: `Estado ${s}`, PAI_Pais: hechos['país'] } })],
  ['municipio', () => ({ ruta: '/geo/municipios', filtro: `estado_id=${hechos.estado}`, id: 'MUN_Municipio', nombre: 'MUN_Nombre', datos: { MUN_Nombre: `Municipio ${s}`, EST_Estado: hechos.estado } })],
  ['sede', () => ({ ruta: '/geo/sedes', filtro: `municipio_id=${hechos.municipio}`, id: 'SED_Sede', nombre: 'SED_Nombre', datos: { SED_Nombre: `Sede ${s}`, MUN_Municipio: hechos.municipio } })],
  ['edificio', () => ({ ruta: '/geo/edificios', filtro: `sede_id=${SEDES.A}`, id: 'EDI_Edificio', nombre: 'EDI_Nombre', datos: { EDI_Nombre: `Edificio ${s}`, SED_Sede: SEDES.A } })],
  ['nivel', () => ({ ruta: '/geo/niveles', filtro: `edificio_id=${hechos.edificio}`, id: 'NIV_Nivel', nombre: 'NIV_Numero_Piso', datos: { NIV_Numero_Piso: `N ${s}`, EDI_Edificio: hechos.edificio } })],
  ['área', () => ({ ruta: '/geo/areas', filtro: `nivel_id=${hechos.nivel}`, id: 'ARE_Area', nombre: 'ARE_Nombre', datos: { ARE_Nombre: `Área ${s}`, NIV_Nivel: hechos.nivel } })],
  ['tipo de conexión', () => ({ ruta: '/cat/tipos-conexion', id: 'TCN_Tipo_Conexion', nombre: 'TCN_Nombre', datos: { TCN_Nombre: `Conexión ${s}` } })],
  ['estado operativo', () => ({ ruta: '/cat/estados-operativos', id: 'EOP_Estado_Operativo', nombre: 'EOP_Nombre', datos: { EOP_Nombre: `Operativo ${s}` } })],
  ['tipo de especificación', () => ({ ruta: '/cat/tipos-especificacion', id: 'TES_Tipo_Especificacion', nombre: 'TES_Nombre', datos: { TES_Nombre: `Dato ${s}` } })],
  ['tipo de activo', () => ({ ruta: '/cat/tipos-activo', id: 'TAC_Tipo_Activo', nombre: 'TAC_Nombre', datos: { TAC_Nombre: `Tipo ${s}`, TAC_Clase: 'COMPUTO' } })],
  ['marca', () => ({ ruta: '/cat/marcas', id: 'MAR_Marca', nombre: 'MAR_Nombre', datos: { MAR_Nombre: `Marca ${s}` } })],
  ['modelo', () => ({ ruta: '/cat/modelos', filtro: `marca_id=${hechos.marca}`, id: 'MOD_Modelo', nombre: 'MOD_Nombre', datos: { MOD_Nombre: `Modelo ${s}`, MAR_Marca: hechos.marca } })],
  ['departamento', () => ({ ruta: '/org/departamentos', id: 'DEP_Departamento', nombre: 'DEP_Nombre', datos: { DEP_Nombre: `Departamento ${s}` } })],
  ['cargo', () => ({ ruta: '/org/cargos', id: 'CAR_Cargo', nombre: 'CAR_Nombre', datos: { CAR_Nombre: `Cargo ${s}` } })],
  ['proveedor', () => ({ ruta: '/compras/proveedores', id: 'PRV_Proveedor', nombre: 'PRV_Nombre', datos: { PRV_Nombre: `Proveedor ${s}` } })],
  ['tipo de mantenimiento', () => ({ ruta: '/mantenimiento/tipos', id: 'TMA_Tipo_Mantenimiento', nombre: 'TMA_Nombre', datos: { TMA_Nombre: `Mantenimiento ${s}` } })],
  ['tipo de movimiento', () => ({ ruta: '/trazabilidad/tipos', id: 'TMO_Tipo_Movimiento', nombre: 'TMO_Nombre', datos: { TMO_Nombre: `Movimiento ${s}` } })],
  ['tipo de licencia', () => ({ ruta: '/soft/tipos-licencia', id: 'TLI_Tipo_Licencia', nombre: 'TLI_Nombre', datos: { TLI_Nombre: `Licencia ${s}` } })],
  ['software', () => ({ ruta: '/soft/software', id: 'SOF_Software', nombre: 'SOF_Nombre', datos: { SOF_Nombre: `Programa ${s}`, SOF_Version: '1', SOF_Fabricante: 'QA' } })],
];

test.describe.configure({ mode: 'serial' });
test.beforeAll(async () => {
  [ti, consulta] = await Promise.all([sesionApi('qa_jefe_ti'), sesionApi('qa_consulta_norte')]);
  const usados = new Set((await lista('/geo/paises')).map((p) => p.PAI_Codigo_ISO));
  const libres = [...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'].flatMap((a) => [`X${a}`, `Q${a}`]).filter((c) => !usados.has(c));
  iso = libres[Math.floor(Math.random() * libres.length)];
});

const lista = async (ruta: string, filtro?: string): Promise<any[]> => {
  const r = await ti.ctx.get(`/api/v1${ruta}?limit=200${filtro ? `&${filtro}` : ''}`);
  expect(r.status(), `${ruta}: ${(await r.text()).slice(0, 200)}`).toBe(200);
  const c = await r.json();
  return Array.isArray(c) ? c : c.items;
};

for (const [nombre, hacer] of casos) {
  test(`${nombre}: crear, listar, editar con versión y rechazos`, async () => {
    const c = hacer();
    const url = `/api/v1${c.ruta}`;
    const vacio = await ti.ctx.post(url, { data: {} });
    expect(vacio.status(), 'vacío').toBe(422);
    expect((await consulta.ctx.post(url, { data: c.datos })).status(), 'CONSULTA no crea').toBe(403);

    const alta = await ti.ctx.post(url, { data: c.datos });
    expect(alta.status(), await alta.text()).toBe(201);
    const creado = await alta.json();
    hechos[nombre] = creado[c.id];
    expect(creado[c.nombre]).toBe(c.datos[c.nombre]);
    const enLista = (await lista(c.ruta, c.filtro)).find((x) => x[c.id] === creado[c.id]);
    expect(enLista, 'recién creado, en la lista').toBeTruthy();

    const repetido = await ti.ctx.post(url, { data: c.datos });
    expect(repetido.status(), `repetido: ${await repetido.text()}`).toBeGreaterThanOrEqual(400);
    expect(repetido.status()).toBeLessThan(500);

    const nuevo = `${String(c.datos[c.nombre])} B`;
    const version = enLista.row_version;
    expect(version, 'la lista trae la versión').toBeGreaterThanOrEqual(1);
    const editado = await ti.ctx.patch(`${url}/${creado[c.id]}`, { data: { [c.nombre]: nuevo }, headers: { 'If-Match': `"${version}"` } });
    expect(editado.status(), await editado.text()).toBe(200);
    // Otra persona que abrió el formulario antes: no pisa lo guardado.
    const viejo = await ti.ctx.patch(`${url}/${creado[c.id]}`, { data: { [c.nombre]: `${nuevo} viejo` }, headers: { 'If-Match': `"${version}"` } });
    expect(viejo.status(), await viejo.text()).toBe(412);
    expect((await consulta.ctx.patch(`${url}/${creado[c.id]}`, { data: { [c.nombre]: 'Ajeno' } })).status(), 'CONSULTA no edita').toBe(403);
    expect((await lista(c.ruta, c.filtro)).find((x) => x[c.id] === creado[c.id])?.[c.nombre]).toBe(nuevo);
  });
}

test('lo que nadie usa se puede quitar, de abajo hacia arriba', async () => {
  for (const [nombre, hacer] of [...casos].reverse()) {
    const c = hacer();
    const url = `/api/v1${c.ruta}/${hechos[nombre]}`;
    expect((await consulta.ctx.delete(url)).status(), `${nombre}: CONSULTA no quita`).toBe(403);
    const r = await ti.ctx.delete(url);
    expect.soft(r.status(), `${nombre}: ${await r.text()}`).toBeLessThan(300);
    const queda = (await lista(c.ruta, c.filtro)).find((x) => x[c.id] === hechos[nombre]);
    const activo = queda && Object.entries(queda).some(([k, v]) => /_(Activo|Estado)$/.test(k) && k !== c.id && v === true);
    expect.soft(activo ?? false, `${nombre} sigue activo: ${JSON.stringify(queda)}`).toBe(false);
  }
});

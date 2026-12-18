/*
 * Funciones adicionales: el administrador del sistema suma a una cuenta algo que su rol no tiene, la persona lo ve sin
 * volver a entrar, lo usa, y al quitárselo desaparece. Todo con clics, como lo haría cada quien.
 */
import { test, expect, type Browser, type Page } from '@playwright/test';
import { SEDES, abrirMenu, consulta, iniciarSesionUi, irA, sufijo, usuario } from '../soporte';

test.describe.configure({ mode: 'serial' });
test.setTimeout(240_000);

let sa: Page;
const abrir = async (browser: Browser, cuenta: string): Promise<Page> => {
  const p = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(p, cuenta);
  return p;
};

/** Abre la cuenta en Usuarios y accesos y deja marcadas solo esas funciones. */
const asignar = async (cuenta: string, ofrecidas: string[], marcadas: string[]): Promise<void> => {
  await irA(sa, '/usuarios');
  await sa.getByPlaceholder('Buscar por nombre, usuario o correo...').fill(cuenta);
  const fila = sa.getByRole('row').filter({ hasText: cuenta });
  await fila.getByRole('button', { name: /^Editar/ }).or(fila.getByRole('button', { name: /^(Más acciones|Acciones)/ })).first().click();
  const opcion = sa.getByRole('menuitem', { name: 'Editar' });
  const d = sa.getByRole('dialog');
  await expect(opcion.or(d).first()).toBeVisible();
  if (await opcion.isVisible()) await opcion.click();
  const casillas = d.getByRole('checkbox', { name: /^(Consultar el inventario|Exportar reportes|Registrar|Gestionar|Aprobar)/ });
  await expect(casillas).toHaveCount(ofrecidas.length);
  for (const f of ofrecidas) await d.getByRole('checkbox', { name: new RegExp(`^${f}`) }).setChecked(marcadas.includes(f));
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);
  await expect(fila.getByText(/funci(ón adicional|ones adicionales)/)).toHaveCount(marcadas.length ? 1 : 0);
};

test.beforeAll(async ({ browser }) => { sa = await abrir(browser, 'qa_superadmin'); });
test.afterAll(async () => { await sa.context().close(); });

test('Compras consulta el inventario solo mientras tiene la función', async ({ browser }) => {
  const ofrecidas = ['Consultar el inventario', 'Registrar empleados', 'Gestionar marcas y modelos', 'Aprobar solicitudes'];
  const cuenta = usuario('qa_funciones_compras').username;
  const p = await abrir(browser, 'qa_funciones_compras');
  const enlace = p.getByRole('button', { name: 'Activos', exact: true });
  await expect(p.getByRole('heading', { level: 1 }).first()).toBeVisible();
  await abrirMenu(p);
  await expect(enlace).toHaveCount(0);

  await asignar(cuenta, ofrecidas, ['Consultar el inventario']);
  // Sin volver a entrar ni recargar.
  await expect(enlace).toBeVisible({ timeout: 30_000 });
  await irA(p, '/activos');
  await expect(p).toHaveURL(/\/activos/);
  await expect(p.getByRole('heading', { name: /^Activos/ })).toBeVisible();
  // Ver no es operar.
  await expect(p.getByRole('button', { name: 'Nuevo activo' })).toHaveCount(0);

  await abrirMenu(p);
  await expect(enlace).toBeVisible();
  await asignar(cuenta, ofrecidas, []);
  await expect(enlace).toHaveCount(0, { timeout: 30_000 });
  await irA(p, '/activos');
  await expect(p).not.toHaveURL(/\/activos/);
  await p.context().close();
});

test('un técnico registra empleados y crea edificios, pero no sedes ni salidas', async ({ browser }) => {
  const ofrecidas = ['Exportar reportes', 'Registrar empleados', 'Registrar equipos', 'Gestionar marcas y modelos', 'Gestionar edificios y áreas', 'Gestionar consumibles', 'Aprobar solicitudes'];
  const cuenta = usuario('qa_funciones_tecnico').username;
  await asignar(cuenta, ofrecidas, ['Registrar empleados', 'Gestionar edificios y áreas']);
  const p = await abrir(browser, 'qa_funciones_tecnico');
  const s = sufijo().replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);

  await irA(p, '/empleados');
  await p.getByRole('button', { name: 'Registrar sin entregar equipos' }).click();
  const d = p.getByRole('dialog', { name: 'Nuevo empleado' });
  await expect(d.getByText('Documento de identidad')).toHaveCount(0);
  await d.getByLabel('Primer nombre', { exact: false }).fill('Rosa');
  await d.getByLabel('Primer apellido', { exact: false }).fill(`Funcion${s}`);
  await d.getByLabel('Correo corporativo', { exact: false }).fill(`rosa.${s}@qa.inventario.local`);
  for (const campo of [/^Departamento/, /^Cargo/, /^Sede/]) {
    await d.getByRole('combobox', { name: campo }).click();
    await p.getByRole('option', { name: campo.source === '^Sede' ? /QA Sede Norte/ : /./ }).first().click();
  }
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);
  const [{ N }] = await consulta<any>('SELECT COUNT(*) N FROM "INV_PERSONA" WHERE "PER_Primer_Apellido" = :a', { a: `Funcion${s}` });
  expect(Number(N)).toBe(1);
  // La salida del empleado sigue siendo de TI.
  await irA(p, `/empleados?q=Funcion${s}`);
  await p.getByRole('row').filter({ hasText: `Funcion${s}` }).getByRole('button', { name: /^(Más acciones|Acciones)/ }).click();
  await expect(p.getByRole('menuitem', { name: 'Editar' })).toBeVisible();
  await expect(p.getByRole('menuitem', { name: /salida|baja/i })).toHaveCount(0);
  await p.keyboard.press('Escape');

  // El centro de catálogos muestra solo ubicaciones, y la geografía no se toca.
  await irA(p, '/config/catalogos');
  await expect(p.getByRole('tab')).toHaveText(['Ubicaciones']);
  const agregar = p.getByRole('button', { name: /^Agregar (país|región|estado|municipio|ciudad|sede|edificio)/i });
  const [lugar] = await consulta<any>('SELECT p."PAI_Nombre" P, e."EST_Nombre" E, m."MUN_Nombre" M, s."SED_Nombre" S FROM "INV_SEDE" s '
    + 'JOIN "INV_MUNICIPIO" m ON m."MUN_Municipio" = s."MUN_Municipio" JOIN "INV_ESTADO" e ON e."EST_Estado" = m."EST_Estado" '
    + 'JOIN "INV_PAIS" p ON p."PAI_Pais" = e."PAI_Pais" WHERE s."SED_Sede" = :s', { s: SEDES.A });
  // País, estado y municipio pueden llamarse igual («Guatemala»): después de cada clic se espera a que cambie el
  // nivel que muestra la ruta (País › Estado o provincia › …), para no tocar la lista anterior mientras se reemplaza.
  const nivel = p.getByRole('main').getByRole('navigation').last().getByRole('listitem').last();
  for (const nombre of [lugar.P, lugar.E, lugar.M, lugar.S] as string[]) {
    await expect(p.getByText(nombre, { exact: true }).last()).toBeVisible();
    await expect(agregar).toHaveCount(0);
    const antes = (await nivel.textContent()) ?? '';
    // La entrada de la lista (no la miga de pan, que puede llamarse igual).
    await p.getByRole('main').locator('ul').getByRole('button', { name: new RegExp(`^${nombre.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}(\\s|$)`) }).first().click();
    await expect(nivel).not.toHaveText(antes);
  }
  await agregar.click();
  await p.getByRole('dialog').getByLabel('Nombre', { exact: false }).fill(`Edificio ${s}`);
  await p.getByRole('dialog').getByRole('button', { name: 'Guardar' }).click();
  await expect(p.getByText(`Edificio ${s}`)).toBeVisible();
  await p.context().close();
  await asignar(cuenta, ofrecidas, []);
});

test('la administración del sistema y la auditoría no reciben funciones', async () => {
  await irA(sa, '/usuarios');
  await sa.getByRole('button', { name: 'Nuevo usuario' }).click();
  const d = sa.getByRole('dialog', { name: 'Crear usuario' });
  for (const [rol, cuantas] of [['Solo consulta', 2], ['Administrador de TI', 0], ['Auditor', 0], ['Administrador del sistema', 0]] as const) {
    await d.getByRole('combobox', { name: /^Rol/ }).click();
    await sa.getByRole('option', { name: rol, exact: true }).click();
    await expect(d.getByText('Funciones adicionales')).toHaveCount(cuantas ? 1 : 0);
    await expect(d.getByRole('checkbox', { name: /^(Exportar reportes|Registrar empleados)/ })).toHaveCount(cuantas);
  }
});

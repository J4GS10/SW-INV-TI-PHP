/*
 * Primeros pasos de una instalación recién entregada, cada rol con lo suyo: el administrador del sistema designa al
 * responsable de TI, TI construye la empresa hasta entregar el primer equipo y el administrador da las demás cuentas.
 * Solo con la base vacía (SOLO_RAIZ=SI, ver e2e.sh). Lo que un formulario exige y aún no existe se crea desde ahí.
 */
import { test, expect, type Page } from '@playwright/test';
import { claveAleatoria, consulta, iniciarSesionUi, irA, sufijo, totpNuevo } from '../soporte';
import { leerQr } from '../qr';

const letras = (s: string) => s.replace(/\d/g, (d) => 'abcdefghij'[Number(d)]);

const cuantos = async (sql: string): Promise<number> => Number((await consulta<any>(sql))[0].N);

/** Escribe un nombre que no está en la lista y elige «Agregar». */
async function agregar(page: Page, campo: import('@playwright/test').Locator, nombre: string): Promise<void> {
  await campo.fill(nombre);
  await page.getByRole('option', { name: `Agregar «${nombre}»` }).click();
  await expect(campo).toHaveValue(nombre);
  await expect(campo).toBeEnabled();
}

test('de la cuenta raíz sola a la primera entrega, cada rol con lo suyo', async ({ page, browser }) => {
  test.setTimeout(420_000);
  test.skip(await cuantos('SELECT COUNT(*) N FROM "INV_USUARIO" WHERE "USU_Rol" = \'ADMIN_TI\'') > 0, 'Ya hay un administrador de TI: corre con SOLO_RAIZ=SI');
  const s = letras(sufijo());

  // --- El administrador del sistema: una sola tarea ---
  await iniciarSesionUi(page, 'qa_superadmin');
  await irA(page, '/usuarios');
  await expect(page.getByText('Designe al responsable de TI')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Nuevo usuario' })).toHaveCount(0);
  await page.getByLabel('Nombre', { exact: false }).first().fill('Ana');
  await page.getByLabel('Apellido').fill(`Responsable${s}`);
  // Es la misma persona: su cuenta de TI usa el correo que la instalación pidió para la cuenta raíz, que se lo cede.
  const correo = 'qa_superadmin@qa.inventario.local';
  await page.getByLabel('Correo').fill(correo);
  await page.getByRole('textbox', { name: /^Usuario/ }).fill(`ti.${s}`);
  await page.getByRole('button', { name: 'Crear cuenta' }).click();
  const temporal = await page.getByRole('dialog').getByRole('textbox').inputValue();
  expect(temporal.length).toBeGreaterThanOrEqual(12);
  await page.getByRole('dialog').getByRole('button').last().click();
  await expect(page.getByRole('row').filter({ hasText: `ti.${s}` })).toContainText(correo);
  await expect(page.getByRole('row').filter({ hasText: 'qa_superadmin ·' })).toContainText(correo);
  await expect(page.getByRole('button', { name: 'Nuevo usuario' })).toBeVisible();

  // --- El responsable de TI: primer ingreso ---
  const ti = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  const omitir = ti.getByRole('dialog').getByRole('button', { name: 'Omitir', exact: true });
  await ti.addLocatorHandler(omitir, async () => { await omitir.click(); });
  const clave = claveAleatoria('Rec', 'Q7');
  await ti.goto('/login');
  await ti.getByLabel('Usuario', { exact: true }).fill(`ti.${s}`);
  await ti.getByLabel('Contraseña', { exact: true }).fill(temporal);
  await ti.getByRole('button', { name: 'Iniciar sesión' }).click();
  await ti.getByLabel('Contraseña temporal').fill(temporal);
  await ti.getByLabel('Nueva contraseña', { exact: true }).fill(clave);
  await ti.getByLabel('Confirmar nueva contraseña').fill(clave);
  await ti.getByRole('button', { name: 'Cambiar y continuar' }).click();
  await ti.getByText('App de autenticación').click();
  const qr = ti.getByRole('img', { name: 'Código QR para configurar la verificación en dos pasos' });
  await expect(qr).toBeVisible();
  const [uri] = await leerQr(await qr.screenshot({ scale: 'device' }));
  await ti.getByLabel('Código de 6 dígitos').fill(await totpNuevo(new URL(uri).searchParams.get('secret')!));
  await ti.getByRole('button', { name: 'Activar' }).click();
  await ti.getByLabel('Guardé estos códigos en un lugar seguro').check();
  await ti.getByRole('button', { name: /^(Entrar al sistema|Continuar)$/ }).click();

  // --- La guía lo lleva por todo lo que falta ---
  await irA(ti, '/inicio');
  await expect(ti.getByText('Puesta en marcha')).toBeVisible();
  await ti.getByRole('button', { name: 'Crear sede' }).click();
  const sede = ti.getByRole('dialog', { name: 'Nueva sede' });
  await sede.getByLabel('Nombre de la sede').fill(`Central ${s}`);
  // El país no viene elegido: sin él no se guarda (antes quedaba en el único que trae la instalación).
  await expect(sede.getByRole('combobox', { name: /^País/ })).toHaveValue('');
  await sede.getByRole('combobox', { name: /^País/ }).fill('Guatemala');
  await ti.getByRole('option', { name: 'Guatemala', exact: true }).click();
  await sede.getByLabel('Departamento o estado').fill(`Región ${s}`);
  await sede.getByLabel('Municipio o ciudad').fill(`Ciudad ${s}`);
  await sede.getByRole('button', { name: 'Crear sede' }).click();
  await expect(sede).toHaveCount(0);
  expect(await cuantos(`SELECT COUNT(*) N FROM "INV_SEDE" s JOIN "INV_MUNICIPIO" m ON m."MUN_Municipio" = s."MUN_Municipio" JOIN "INV_ESTADO" e ON e."EST_Estado" = m."EST_Estado" JOIN "INV_PAIS" p ON p."PAI_Pais" = e."PAI_Pais" WHERE p."PAI_Codigo_ISO" = 'GT'`)).toBe(1);
  await expect(ti.getByRole('button', { name: 'Crear sede' })).toHaveCount(0);

  // Sin un área no se puede entregar nada: la guía la pide antes de que haga falta.
  await ti.getByRole('button', { name: 'Crear área' }).click();
  const area = ti.getByRole('dialog', { name: 'Crear área' });
  const edificio = area.getByLabel('Nombre del edificio');
  const piso = area.getByLabel('Número de piso');
  const nombreArea = area.getByLabel('Nombre del área');
  // Los edificios de la sede llegan un momento después: hasta entonces no se sabe si se elige uno o se crea.
  await expect(area.getByRole('combobox', { name: /^Edificio/ })).toHaveText(/[\p{L}\d]/u);
  if (await edificio.isVisible()) await edificio.fill(`Torre ${s}`);
  if (await piso.isVisible()) await piso.fill('1');
  await nombreArea.fill(`Contabilidad ${s}`);
  await area.getByRole('button', { name: 'Crear área' }).click();
  await expect(area).toHaveCount(0);
  await expect(ti.getByRole('button', { name: 'Crear área' })).toHaveCount(0);

  await ti.getByRole('link', { name: 'Ir a departamentos' }).click();
  for (const [pestana, boton, nombre] of [['Departamentos', 'Nuevo departamento', `Finanzas ${s}`], ['Cargos', 'Nuevo cargo', `Analista ${s}`]]) {
    await ti.getByRole('tab', { name: pestana }).click();
    await ti.getByRole('button', { name: boton }).click();
    const d = ti.getByRole('dialog', { name: boton });
    await d.getByLabel('Nombre').fill(nombre);
    await d.getByRole('button', { name: 'Guardar' }).click();
    await expect(d).toHaveCount(0);
    await expect(ti.getByRole('row').filter({ hasText: nombre })).toBeVisible();
  }

  // Empleado: el departamento de la lista y un cargo que se agrega ahí mismo.
  await irA(ti, '/empleados');
  await ti.getByRole('button', { name: 'Registrar sin entregar equipos' }).click();
  const p = ti.getByRole('dialog', { name: 'Nuevo empleado' });
  await p.getByLabel('Primer nombre').fill('Carla');
  await p.getByLabel('Primer apellido').fill(`Empleada${s}`);
  await p.getByLabel('Correo corporativo').fill(`carla.${s}@e2e.local`);
  await p.getByRole('combobox', { name: /^Departamento/ }).click();
  await ti.getByRole('option', { name: `Finanzas ${s}` }).click();
  await agregar(ti, p.getByRole('combobox', { name: /^Cargo/ }), `Tesorería ${s}`);
  await p.getByRole('combobox', { name: /^Sede/ }).click();
  await ti.getByRole('option', { name: new RegExp(`Central ${s}`) }).click();
  await p.getByRole('button', { name: 'Guardar' }).click();
  await expect(p).toHaveCount(0);

  // Primer equipo: su modelo, marca y tipo se crean desde el mismo formulario.
  await equipoConTodoNuevo(ti, s);
  const activo = ti.getByRole('dialog').filter({ hasText: 'Clasificación' });
  await activo.getByRole('textbox', { name: /^Número de serie/ }).fill(`SN-${s}`);
  const sedeActivo = activo.getByRole('combobox', { name: /^Sede/ });
  if (!/Central/.test((await sedeActivo.textContent()) ?? '')) {
    await sedeActivo.click();
    await ti.getByRole('option', { name: new RegExp(`Central ${s}`) }).click();
  }
  const alta = ti.waitForResponse((x) => /\/core\/activos\/?$/.test(x.url()) && x.request().method() === 'POST');
  await activo.getByRole('button', { name: /^(Guardar|Registrar|Crear)/ }).last().click();
  const hecho = await alta;
  expect(hecho.status(), await hecho.text()).toBe(201);

  // Con todo registrado, la guía desaparece sola.
  await irA(ti, '/inicio');
  await expect(ti.getByRole('heading', { name: 'Mis tareas' })).toBeVisible();
  await expect(ti.getByText('Puesta en marcha')).toHaveCount(0);

  // --- El administrador del sistema da cuenta a la empleada que registró TI, con la sede que registró TI ---
  await irA(page, '/usuarios');
  await page.getByRole('button', { name: 'Nuevo usuario' }).click();
  const cuenta = page.getByRole('dialog', { name: 'Crear usuario' });
  await cuenta.getByRole('combobox', { name: /^Empleado/ }).fill(`Empleada${s}`);
  await page.getByRole('option').filter({ hasText: `Empleada${s}` }).first().click();
  await cuenta.getByRole('textbox', { name: /^Usuario/ }).fill(`carla_${s}`);
  await cuenta.getByRole('combobox', { name: /^Rol/ }).click();
  await page.getByRole('option', { name: 'Técnico', exact: true }).click();
  const elegida = cuenta.getByRole('button', { name: new RegExp(`^Central ${s}`) });
  await expect(elegida).toBeVisible();
  await expect(cuenta.getByRole('button', { name: 'Crear sede nueva' })).toHaveCount(0);
  await cuenta.getByLabel('Contraseña temporal', { exact: false }).first().fill(claveAleatoria('Tmp.', 'Xq7'));
  const creada = page.waitForResponse((x) => /\/org\/usuarios\/?$/.test(x.url()) && x.request().method() === 'POST');
  await cuenta.getByRole('button', { name: 'Guardar' }).click();
  const res = await creada;
  expect(res.status(), await res.text()).toBe(201);
});

/** Deja abierto el alta de un equipo con un modelo, una marca y un tipo creados sin salir de ella. */
async function equipoConTodoNuevo(page: Page, s: string): Promise<void> {
  await irA(page, '/activos');
  await page.getByRole('button', { name: 'Nuevo activo' }).first().click();
  const activo = page.getByRole('dialog').filter({ hasText: 'Clasificación' });
  await activo.getByRole('button', { name: 'Crear modelo nuevo' }).click();
  const modelo = page.getByRole('dialog', { name: 'Crear modelo' });
  await agregar(page, modelo.getByRole('combobox', { name: /^Marca/ }), `Marca ${s}`);
  await modelo.getByRole('button', { name: 'Crear tipo de equipo nuevo' }).click();
  const tipo = page.getByRole('dialog', { name: 'Nuevo tipo de activo' });
  await tipo.getByLabel('Nombre').first().fill(`Tipo ${s}`);
  await tipo.getByRole('button', { name: 'Crear tipo' }).click();
  // Ya creado, la ventana pasa a llamarse como el tipo y sigue abierta para completar su ficha.
  const creado = page.getByRole('dialog', { name: new RegExp(`Tipo ${s}`) });
  await creado.getByRole('button', { name: 'Cerrar' }).click();
  await expect(creado).toHaveCount(0);
  await modelo.getByLabel('Nombre del modelo').fill(`Modelo ${s}`);
  await modelo.getByRole('button', { name: 'Guardar' }).click();
  await expect(modelo).toHaveCount(0);
  await expect(activo.getByRole('combobox', { name: /^Modelo/ })).toHaveValue(new RegExp(`Modelo ${s}`));
  await expect(activo.getByRole('combobox', { name: /^Tipo/ })).toContainText(`Tipo ${s}`);
}

test('TI registra un equipo cuyo modelo, marca y tipo aún no existen', async ({ page }) => {
  test.setTimeout(180_000);
  test.skip(await cuantos('SELECT COUNT(*) N FROM "INV_USUARIO" WHERE "USU_Username" = \'qa_jefe_ti\'') === 0, 'Solo con las cuentas de la suite');
  await iniciarSesionUi(page, 'qa_jefe_ti');
  await equipoConTodoNuevo(page, letras(sufijo()));
});

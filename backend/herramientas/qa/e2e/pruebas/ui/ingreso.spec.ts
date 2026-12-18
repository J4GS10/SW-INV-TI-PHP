/*
 * Ingreso a bodega de punta a punta en el navegador: Compras registra lo que llegó, un técnico
 * clasifica y confirma, completa la serie y queda el acta. Valida también los avisos mientras se escribe.
 */
import { test, expect } from '@playwright/test';
import { iniciarSesionUi, llenarOrdenDeCompra, sesionApi, sufijo } from '../soporte';
import { tipoYModelo } from '../datos';

/** PNG válido de 1×1 píxel: el servidor revisa el contenido del archivo, no solo su extensión. */
const PNG_1X1 = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');

test('Compras registra, TI confirma y el técnico completa', async ({ browser }) => {
  const jefe = await sesionApi('qa_jefe_ti');
  const nombreProveedor = `Proveedor E2E ${sufijo()}`;
  expect((await jefe.ctx.post('/api/v1/compras/proveedores', { data: { PRV_Nombre: nombreProveedor } })).status()).toBe(201);
  const cat = await tipoYModelo();
  const factura = `F-E2E-${sufijo()}`;
  const producto = `Laptop E2E ${sufijo()}`;

  // --- Compras ---
  const compras = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(compras, 'qa_compras_norte');
  await expect(compras).toHaveURL(/\/inicio$/);
  await compras.getByRole('link', { name: /Nuevo ingreso/ }).click();
  const guardar = compras.getByRole('button', { name: 'Registrar ingreso' });
  await expect(guardar).toBeDisabled();

  await compras.getByRole('combobox', { name: 'Proveedor' }).fill(nombreProveedor);
  await compras.getByRole('option', { name: nombreProveedor }).click();
  await compras.getByLabel('Factura o envío').fill(factura);
  await llenarOrdenDeCompra(compras);
  await compras.getByRole('textbox', { name: 'Producto' }).fill(producto);

  // Avisa mientras se escribe, no al guardar.
  await compras.getByRole('textbox', { name: 'Costo unitario' }).fill('abc');
  await expect(compras.getByText('Número con hasta 2 decimales')).toBeVisible();
  await compras.getByRole('textbox', { name: 'Costo unitario' }).fill('1250.00');
  await compras.getByRole('textbox', { name: 'Cantidad' }).fill('1');
  // La foto de la factura: el técnico verá que existe, pero no podrá abrirla (muestra precios).
  const archivo = `factura-${sufijo()}.png`;
  await compras.locator('input[type=file]').setInputFiles({ name: archivo, mimeType: 'image/png', buffer: PNG_1X1 });
  await expect(compras.getByText(archivo)).toBeVisible();
  await expect(guardar).toBeEnabled();
  await guardar.click();
  await expect(compras).toHaveURL(/\/ingresos\/\d+$/);
  await expect(compras.getByText('TI debe confirmar lo recibido')).toBeVisible();
  await expect(compras.getByRole('button', { name: 'Acta de recibido' })).toHaveCount(0);
  const url = new URL(compras.url()).pathname;

  // Una factura repetida se avisa al salir del campo.
  // El último proveedor viene precargado.
  await compras.goto('/ingresos/nuevo');
  await expect(compras.getByRole('combobox', { name: 'Proveedor' })).toHaveValue(nombreProveedor);
  await compras.getByLabel('Factura o envío').fill(factura);
  await llenarOrdenDeCompra(compras);
  await compras.getByLabel('Factura o envío').blur();
  await expect(compras.getByText('Esta factura ya está registrada')).toBeVisible();

  // --- Técnico ---
  const tecnico = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  await iniciarSesionUi(tecnico, 'qa_tecnico_norte');
  await tecnico.goto(url);
  await expect(tecnico.getByText(producto)).toBeVisible();
  await expect(tecnico.getByText('1250.00')).toHaveCount(0);
  // Lo que registró Compras se lee entero; el archivo se lista sin poder abrirlo.
  await expect(tecnico.getByText(nombreProveedor).first()).toBeVisible();
  await expect(tecnico.getByText(archivo)).toBeVisible();
  await expect(tecnico.getByRole('button', { name: `Descargar ${archivo}` })).toHaveCount(0);
  await expect(tecnico.getByText('Solo Compras, Administración de TI y Auditoría abren los archivos', { exact: false })).toBeVisible();
  await tecnico.getByLabel('Clasificar como').click();
  await tecnico.getByRole('option', { name: 'Activo' }).click();
  await tecnico.getByLabel('Tipo de activo').fill(cat.nombre);
  await tecnico.getByRole('option', { name: cat.nombre }).click();
  await tecnico.getByLabel('Modelo', { exact: true }).click();
  await tecnico.getByRole('option').first().click();
  await tecnico.getByRole('button', { name: 'Confirmar lo recibido' }).click();
  await expect(tecnico.getByText('Ya entró al inventario')).toBeVisible();

  await tecnico.getByRole('link', { name: 'Por completar' }).first().click();
  // La bandeja tiene lo pendiente de todos los ingresos: se escribe en la tarjeta del producto recién recibido.
  const unidad = tecnico.locator('.MuiCard-root').filter({ hasText: producto });
  await expect(unidad).toHaveCount(1);
  await unidad.getByLabel('Serie').fill(`SN-E2E-${sufijo()}`);
  await unidad.getByLabel('Serie').press('Enter');
  await expect(tecnico.getByText('completado', { exact: false }).first()).toBeVisible();
  await expect(tecnico.getByRole('button', { name: /Imprimir 1 etiqueta/ })).toBeVisible();

  // --- Compras recibe el acta ---
  await compras.goto(url);
  await expect(compras.getByRole('button', { name: 'Acta de recibido' })).toBeVisible();
  await expect(compras.getByRole('button', { name: `Descargar ${archivo}` })).toBeVisible();
  // El acta se abre en el visor (sin descargarse sola); el PDF se baja con su botón Descargar.
  await compras.getByRole('button', { name: 'Acta de recibido' }).click();
  const visor = compras.getByRole('dialog', { name: /\.pdf$/ });
  await expect(visor).toBeVisible({ timeout: 30_000 });
  const descarga = compras.waitForEvent('download', { timeout: 30_000 });
  await visor.getByRole('button', { name: 'Descargar' }).first().click();
  expect((await descarga).suggestedFilename()).toContain('acta-recibido');
  await visor.getByRole('button', { name: 'Cerrar' }).click();
  await expect(compras.getByText('En bodega, por completar').or(compras.getByText('Completo')).first()).toBeVisible();
});

test('un ingreso a medio escribir sobrevive a una recarga como borrador', async ({ browser }) => {
  const jefe = await sesionApi('qa_jefe_ti');
  const nombreProveedor = `Proveedor borrador ${sufijo()}`;
  expect((await jefe.ctx.post('/api/v1/compras/proveedores', { data: { PRV_Nombre: nombreProveedor } })).status()).toBe(201);
  const factura = `F-BOR-${sufijo()}`;
  const producto = `Monitor borrador ${sufijo()}`;

  const compras = await (await browser.newContext({ ignoreHTTPSErrors: true })).newPage();
  // Al recargar con datos sin guardar, el navegador pregunta si salir: se acepta, el borrador ya está guardado.
  compras.on('dialog', (dialogo) => { void dialogo.accept(); });
  await iniciarSesionUi(compras, 'qa_compras_norte');
  await expect(compras).toHaveURL(/\/inicio$/);
  // El formulario propone proveedor, sede y moneda al cargar: se escribe cuando ya los propuso, como una persona que
  // ve la pantalla (escribir en el mismo instante pegaba el texto detrás de la sugerencia).
  const propuesta = compras.waitForResponse((r) => /\/goods-receipts\/form-context(\?|$)/.test(r.url()));
  const proveedores = compras.waitForResponse((r) => r.url().includes('/compras/proveedores?'));
  await compras.getByRole('link', { name: /Nuevo ingreso/ }).click();
  await Promise.all([propuesta, proveedores]);
  await expect(compras.getByRole('combobox', { name: 'Origen del ingreso' })).not.toHaveText('');
  await compras.getByRole('combobox', { name: 'Proveedor' }).fill(nombreProveedor);
  await compras.getByRole('option', { name: nombreProveedor }).click();
  await compras.getByLabel('Factura o envío').fill(factura);
  await llenarOrdenDeCompra(compras);
  await compras.getByRole('textbox', { name: 'Producto' }).fill(producto);
  await compras.getByRole('textbox', { name: 'Costo unitario' }).fill('980.50');
  await compras.getByRole('textbox', { name: 'Cantidad' }).fill('3');
  await compras.getByLabel('Notas').fill('Llegó con la caja golpeada');

  // El borrador se guarda en el navegador, por usuario, poco después de dejar de escribir.
  const borradores = () => compras.evaluate(() => Object.keys(window.localStorage).filter((k) => k.startsWith('borrador:') && k.endsWith(':goods-receipt')));
  await expect.poll(borradores).toHaveLength(1);

  await compras.reload();
  await expect(compras.getByText('Tiene un borrador de este formulario', { exact: false })).toBeVisible();
  await compras.getByRole('button', { name: 'Continuar' }).click();
  await expect(compras.getByRole('combobox', { name: 'Proveedor' })).toHaveValue(nombreProveedor);
  await expect(compras.getByLabel('Factura o envío')).toHaveValue(factura);
  await expect(compras.getByRole('textbox', { name: 'Producto' })).toHaveValue(producto);
  await expect(compras.getByRole('textbox', { name: 'Costo unitario' })).toHaveValue('980.50');
  await expect(compras.getByRole('textbox', { name: 'Cantidad' })).toHaveValue('3');
  await expect(compras.getByLabel('Notas')).toHaveValue('Llegó con la caja golpeada');

  // Se guarda sin reescribir nada y el borrador desaparece.
  await compras.getByRole('button', { name: 'Registrar ingreso' }).click();
  await expect(compras).toHaveURL(/\/ingresos\/\d+$/);
  await expect(compras.getByText(producto)).toBeVisible();
  await expect.poll(borradores).toHaveLength(0);
  await compras.goto('/ingresos/nuevo');
  await expect(compras.getByText('Tiene un borrador de este formulario', { exact: false })).toHaveCount(0);
});

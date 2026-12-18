/*
 * Entrega de puesto sin salir del formulario: la persona que recibe y el área de destino no existen, se crean
 * desde sus selectores (encima de la entrega, sin perder lo escrito) y la entrega termina con ellas.
 */
import { test, expect } from '@playwright/test';
import { SEDES, consulta, iniciarSesionUi, irA, sesionApi, sufijo } from '../soporte';
import { altaApi, hex, kardexDe, tipoYModelo } from '../datos';

test('entrega con la persona y el área creadas desde sus selectores', async ({ page }) => {
  test.setTimeout(180_000);
  const jefe = await sesionApi('qa_entrega_ti');
  const cat = await tipoYModelo('COMPUTO');
  const equipo = await altaApi(jefe, cat.modelo, cat.tipo);
  const s = sufijo();
  const nombre = 'Lucía';
  // Los nombres solo admiten letras (el servidor rechaza cifras): el sufijo se pasa a letras.
  const apellido = `Prueba${s.replace(/\d/g, (d) => 'abcdefghij'[Number(d)])}`;
  const area = `Sala E2E ${s}`;

  await iniciarSesionUi(page, 'qa_entrega_ti');
  await irA(page, '/activos');
  await page.getByRole('button', { name: 'Entrega de puesto' }).first().click();
  const entrega = page.getByRole('dialog', { name: /Entrega de puesto/ });
  await expect(entrega).toBeVisible();

  // Primero el equipo: debe seguir en la lista después de crear persona y área.
  const buscar = entrega.getByPlaceholder('Código, serie, hostname o modelo');
  await buscar.fill(equipo.ACT_Codigo_Interno);
  await buscar.press('Enter');
  await expect(entrega.getByText(equipo.ACT_Codigo_Interno).first()).toBeVisible();

  // --- Persona que no existe: se crea desde el selector con lo escrito como nombre ---
  await entrega.getByRole('combobox', { name: 'Persona que recibe' }).fill(`${nombre} ${apellido}`);
  await page.getByRole('button', { name: `Crear persona «${nombre} ${apellido}»` }).click();
  const alta = page.getByRole('dialog', { name: 'Nuevo empleado' });
  await expect(alta.getByLabel('Primer nombre')).toHaveValue(nombre);
  await expect(alta.getByLabel('Primer apellido')).toHaveValue(apellido);
  await alta.getByLabel('Departamento').click();
  await page.getByRole('option').first().click();
  await alta.getByLabel('Cargo').click();
  await page.getByRole('option').first().click();
  // El correo se sugiere a partir del nombre (botón de la sugerencia o campo ya lleno); si no, se escribe.
  const correo = alta.getByLabel('Correo corporativo');
  if (!(await correo.inputValue())) await correo.fill(`lucia.${apellido.toLowerCase()}@e2e.local`);
  await alta.getByRole('button', { name: 'Guardar' }).click();
  await expect(alta).toHaveCount(0);
  await expect(entrega.getByRole('combobox', { name: 'Persona que recibe' })).toHaveValue(new RegExp(`${nombre} ${apellido}`));
  await expect(entrega.getByText(equipo.ACT_Codigo_Interno).first()).toBeVisible();

  // --- Área que no existe: se crea con su ubicación dentro del alcance (sede única de la cuenta) ---
  // Al elegir a la persona puede llegar un área sugerida justo mientras se escribe: se escribe hasta que quede lo tecleado.
  const destino = entrega.getByRole('combobox', { name: 'Área de destino' });
  await expect(async () => {
    await destino.fill(area);
    await expect(destino).toHaveValue(area, { timeout: 1000 });
  }).toPass();
  await page.getByRole('button', { name: `Crear área «${area}»` }).click();
  const altaArea = page.getByRole('dialog', { name: 'Crear área' });
  await expect(altaArea.getByLabel('Nombre del área')).toHaveValue(area);
  // Sin edificios en la sede ya viene en «Otro edificio»; con alguno (otra prueba en paralelo), se elige.
  const edificio = altaArea.getByRole('combobox', { name: /^Edificio/ });
  if (!/Otro edificio/.test((await edificio.textContent()) ?? '')) {
    await edificio.click();
    await page.getByRole('option', { name: 'Otro edificio (escribir el nombre)' }).click();
  }
  await altaArea.getByLabel('Nombre del edificio').fill(`Torre E2E ${s}`);
  await altaArea.getByLabel('Número de piso').fill('3');
  await altaArea.getByRole('button', { name: 'Crear área' }).click();
  await expect(altaArea).toHaveCount(0);
  await expect(entrega.getByRole('combobox', { name: 'Área de destino' })).toHaveValue(area);

  // --- Se termina la entrega con lo creado ---
  await entrega.getByRole('button', { name: /Entregar 1 equipo/ }).click();
  await expect(page.getByText(`Se entregó 1 equipo a ${nombre} ${apellido}`, { exact: false })).toBeVisible();

  // --- Evidencia de la entrega (mejora 12): foto en «Evidencias (opcional)» y visible en Trazabilidad ---
  const foto = `foto-entrega-${s}.png`;
  // PNG de 1×1 real: el servidor revisa el tipo del contenido, no solo la extensión.
  const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');
  const evidencias = page.getByRole('region', { name: 'Evidencias (opcional)' });
  await expect(evidencias).toBeVisible();
  const subida = page.waitForResponse((r) => r.url().includes('/adjuntos/eventos/') && r.request().method() === 'POST');
  await evidencias.getByTestId('attachment-input').setInputFiles({ name: foto, mimeType: 'image/png', buffer: png });
  const subidaHecha = await subida;
  expect(subidaHecha.status(), await subidaHecha.text()).toBe(201);
  await expect(evidencias.getByText(foto)).toBeVisible();
  await page.getByRole('dialog').getByRole('button', { name: 'Cerrar' }).last().click();

  await irA(page, '/trazabilidad');
  // The filtered list replaces the full one: a tap while it arrives lands on a row that moves.
  const filtrada = page.waitForResponse((r) => r.url().includes('/inventario/kardex?') && r.url().includes(`texto=${equipo.ACT_Codigo_Interno}`));
  await page.getByPlaceholder('Buscar por código, nombre, motivo o documento').fill(equipo.ACT_Codigo_Interno);
  await filtrada;
  const fila = page.getByRole('row').filter({ hasText: equipo.ACT_Codigo_Interno }).filter({ hasText: /Asignación/ }).first();
  await expect(fila).toBeVisible();
  await fila.click();
  const detalle = page.getByRole('dialog');
  await expect(detalle.getByText('Documentos')).toBeVisible();
  await expect(detalle.getByText(foto)).toBeVisible();
  await page.keyboard.press('Escape');

  // La persona quedó en la sede del alcance, el equipo asignado a ella en el área nueva, y el kardex lo registra.
  const [persona] = await consulta<{ ID: string; SEDE: number }>(
    // PER_Persona ya es el uuid en hex (CHAR 32): se compara tal cual.
    'SELECT "PER_Persona" ID, "SED_Sede" SEDE FROM "INV_PERSONA" WHERE "PER_Primer_Nombre" = :n AND "PER_Primer_Apellido" = :a', { n: nombre, a: apellido });
  expect(Number(persona.SEDE)).toBe(SEDES.A);
  const abiertos = await consulta<{ AREA: string }>(
    'SELECT ar."ARE_Nombre" AREA FROM "INV_MOVIMIENTO" m JOIN "INV_AREA" ar ON ar."ARE_Area" = m."ARE_Area" '
    + 'WHERE m."ACT_Activo" = :e AND m."PER_Persona" = :p AND m."MOV_Fecha_Devolucion" IS NULL', { e: hex(equipo.ACT_Activo), p: persona.ID });
  expect(abiertos.map((m) => m.AREA)).toEqual([area]);
  // La toma física de qr.spec puede cerrarse en la misma sede mientras tanto y contar este equipo: no es de esta prueba.
  expect((await kardexDe(equipo.ACT_Activo)).map((k) => k.KDX_TIPO).filter((t) => t !== 'INVENTARIO_FISICO')).toEqual(['ALTA', 'ASIGNACION']);
});

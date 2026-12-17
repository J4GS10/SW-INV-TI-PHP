/* Una cuenta de administración sin empleado que recibe sus avisos en el buzón de una cuenta personal. */
import { test, expect } from '@playwright/test';
import { abrirMenu, claveAleatoria, consulta, iniciarSesionUi, irA, sufijo, usuario } from '../soporte';

test('el administrador del sistema crea otra cuenta de administración con el correo de un empleado', async ({ page }) => {
  const u = usuario('qa_superadmin');
  const s = sufijo();
  const [{ C: correo }] = await consulta<any>(
    'SELECT LOWER(p."PER_Email_Corporativo") C FROM "INV_USUARIO" u JOIN "INV_PERSONA" p ON p."PER_Persona" = u."PER_Persona" WHERE u."USU_Username" = :u', { u: u.username });
  await iniciarSesionUi(page, 'qa_superadmin');
  await irA(page, '/usuarios');
  await page.getByRole('button', { name: 'Nuevo usuario' }).click();
  const d = page.getByRole('dialog', { name: 'Crear usuario' });
  await d.getByLabel('Cuenta de administración sin empleado').check();
  await expect(d.getByRole('combobox', { name: /^Empleado/ })).toHaveCount(0);
  await d.getByLabel('Nombre de la cuenta').fill('Respaldo');
  await d.getByRole('textbox', { name: /^Usuario/ }).fill(`adm_${s}`);
  await d.getByLabel('Correo de avisos').fill(correo);
  // Solo roles que administran el sistema, y sin Microsoft ni Google.
  await expect(d.getByLabel('Inicio de sesión único (SSO)')).toHaveCount(0);
  await d.getByRole('combobox', { name: /^Rol/ }).click();
  await expect(page.getByRole('option')).toHaveText(['Administrador del sistema', 'Administrador de seguridad']);
  await page.getByRole('option', { name: 'Administrador del sistema' }).click();
  await d.getByLabel('Contraseña temporal', { exact: false }).first().fill(claveAleatoria('Tmp.', 'Xq7'));
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d).toHaveCount(0);
  await page.getByPlaceholder('Buscar por nombre, usuario o correo...').fill(`adm_${s}`);
  const fila = page.getByRole('row').filter({ hasText: `adm_${s}` });
  await expect(fila).toContainText(correo);
  await expect(fila).not.toContainText('interna.invalid');

  const [{ N }] = await consulta<any>('SELECT COUNT(*) N FROM "INV_USUARIO" WHERE "USU_Notification_Email" = :c AND "USU_Username" = :u', { c: correo, u: `adm_${s}` });
  expect(Number(N)).toBe(1);
});

test('el administrador del sistema cambia el correo de avisos de su propia cuenta con su contraseña', async ({ page }) => {
  const s = sufijo();
  await iniciarSesionUi(page, 'qa_superadmin');
  await irA(page, '/usuarios');
  await abrirMenu(page);
  await page.getByRole('button', { name: /Administrador del sistema/ }).click();
  await page.getByRole('menuitem', { name: 'Seguridad de la cuenta' }).click();
  const d = page.getByRole('dialog');
  await d.getByRole('listitem').filter({ hasText: 'Correo de avisos' }).getByRole('button', { name: 'Cambiar' }).click();
  await d.getByLabel('Nuevo correo de avisos').fill(`avisos.${s}@e2e.local`);
  await d.getByLabel('Contraseña actual').fill('equivocada');
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d.getByRole('alert')).toBeVisible();
  await d.getByLabel('Contraseña actual').fill(usuario('qa_superadmin').password);
  await d.getByRole('button', { name: 'Guardar' }).click();
  await expect(d.getByText(`avisos.${s}@e2e.local`)).toBeVisible();
});

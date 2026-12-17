/*
 * El administrador del sistema define a dónde se copian los respaldos, con clics y contra un servidor SFTP de verdad:
 * una clave mala se explica sin perder lo escrito, la buena empieza a copiar, y quitarlo lo borra.
 */
import { test, expect } from '@playwright/test';
import { conCerrojo, iniciarSesionUi, irA, usuario } from '../soporte';

test('destino de los respaldos: clave mala, corrección, copia en marcha y retiro', async ({ page }) => {
  test.skip(process.env.QA_REPLICA !== 'SI', 'Necesita el servicio de réplica de prueba (AISLADO=SI)');
  test.setTimeout(420_000);
  await conCerrojo('destino-respaldos', async () => {
    const propia = usuario('qa_superadmin').password;
    await iniciarSesionUi(page, 'qa_superadmin');
    await irA(page, '/config/estado');
    await expect(page.getByText('Todavía no hay una segunda copia.', { exact: false })).toBeVisible();
    await expect(page.getByText('Instancias de la aplicación', { exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Definir destino' }).click();

    const dialogo = page.getByRole('dialog');
    await dialogo.getByLabel(/^Servidor \(nombre o IP\)/).fill('nas-pruebas');
    await dialogo.getByLabel(/^Puerto/).fill('2022');
    await dialogo.getByLabel(/^Carpeta/).fill('inventario/copias');
    await dialogo.getByLabel(/^Usuario/).fill('respaldo');
    await dialogo.getByLabel(/^Contraseña/).fill('equivocada');
    await dialogo.getByLabel(/^Su contraseña de este sistema/).fill(propia);
    await dialogo.getByRole('button', { name: 'Probar y guardar' }).click();
    await expect(dialogo.getByText('El servidor rechazó el usuario o la contraseña.')).toBeInViewport({ timeout: 90_000 });
    await expect(dialogo.getByLabel(/^Servidor \(nombre o IP\)/)).toHaveValue('nas-pruebas');

    await dialogo.getByLabel(/^Contraseña/).fill('clave-del-nas-de-prueba');
    await dialogo.getByRole('button', { name: 'Probar y guardar' }).click();
    await expect(dialogo).toHaveCount(0, { timeout: 90_000 });
    await expect(page.getByText('nas-pruebas:2022/inventario/copias')).toBeVisible();
    await expect(page.getByText(/Huella del servidor: SHA256:/).first()).toBeVisible();
    await expect(page.getByText(/Última copia correcta/)).toBeVisible({ timeout: 90_000 });

    // Nada de lo que llega a la pantalla trae la clave; al cambiarlo hay que escribirla de nuevo.
    const [respuesta] = await Promise.all([page.waitForResponse((r) => r.url().includes('/gov/backup-destination')), page.reload()]);
    expect(await respuesta.text()).not.toContain('clave-del-nas-de-prueba');
    await page.getByRole('button', { name: 'Cambiar destino' }).click();
    await expect(dialogo.getByLabel(/^Contraseña/)).toHaveValue('');
    await dialogo.getByRole('button', { name: 'Cancelar' }).click();

    await page.getByRole('button', { name: 'Quitar destino' }).click();
    await dialogo.getByLabel('Su contraseña de este sistema').fill(propia);
    await dialogo.getByRole('button', { name: 'Quitar destino' }).click();
    await expect(page.getByRole('button', { name: 'Definir destino' })).toBeVisible();
    // Los teléfonos usan la misma cuenta: entre todos no pueden pasar de los 5 cambios por minuto que admite la API.
    await page.waitForTimeout(40_000);
  });
});

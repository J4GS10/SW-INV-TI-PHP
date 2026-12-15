import { defineConfig, devices } from '@playwright/test';

/*
 * Pruebas de punta a punta dentro de la ventana sobre producción (herramientas/qa/e2e.sh).
 * Navegador -> frontend -> API -> Oracle/Redis/MinIO/correo, en Chromium, Firefox,
 * WebKit (motor de Safari) y vista móvil (Pixel 7 e iPhone 15).
 *
 * El certificado del sitio de prueba (e2e.inventario.local) lo emite la CA interna de Caddy: se acepta solo
 * aquí (ignoreHTTPSErrors), nunca en un cliente de producción.
 */
const evidencia = process.env.QA_EVIDENCIA ?? 'evidencia';
const comun = {
  baseURL: process.env.QA_URL ?? 'https://e2e.inventario.local',
  ignoreHTTPSErrors: true,
  locale: 'es-GT',
  timezoneId: 'America/Guatemala',
  trace: 'retain-on-failure' as const,
  screenshot: 'only-on-failure' as const,
  video: 'retain-on-failure' as const,
  actionTimeout: 15_000,
  navigationTimeout: 30_000,
};

export default defineConfig({
  testDir: './pruebas',
  outputDir: `${evidencia}/resultados`,
  timeout: 120_000,
  expect: { timeout: 15_000 },
  // Las pruebas escriben en la misma base: cada archivo es independiente y usa datos propios.
  fullyParallel: false,
  workers: 3,
  retries: 0,
  reporter: [
    ['list'],
    ['html', { outputFolder: `${evidencia}/informe`, open: 'never' }],
    ['json', { outputFile: `${evidencia}/resultados.json` }],
  ],
  use: comun,
  projects: [
    // API y base de datos: una sola vez (no dependen del navegador).
    // Datos de muestra ordenados (5 por entidad) para probar la instalación aislada como si fuera producción.
    { name: 'muestra', testMatch: /muestra\/.*\.spec\.ts/, use: { ...comun } },
    { name: 'api', testMatch: /api\/.*\.spec\.ts/, use: { ...comun } },
    // Recorrido completo del cliente con cuentas creadas desde la interfaz: una vez, en Chromium.
    { name: 'recorrido', testMatch: /recorrido\/.*\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...comun } },
    // Lo que hace a diario quien usa el sistema, todo con clics (empleados, movimientos, consumibles, red, compras…).
    { name: 'usuario', testMatch: /usuario\/.*\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...comun } },
    { name: 'chromium', testMatch: /ui\/.*\.spec\.ts/, use: { ...devices['Desktop Chrome'], ...comun } },
    { name: 'firefox', testMatch: /ui\/.*\.spec\.ts/, use: { ...devices['Desktop Firefox'], ...comun } },
    { name: 'webkit', testMatch: /ui\/.*\.spec\.ts/, use: { ...devices['Desktop Safari'], ...comun } },
    // Web en el celular: todas las pantallas y todo el trabajo diario de cada rol, como en la PC. Los contextos que
    // abre cada prueba (browser.newContext) heredan el dispositivo: pantalla, toque y agente de usuario.
    { name: 'movil-android', testMatch: /(ui|usuario)\/.*\.spec\.ts/, use: { ...devices['Pixel 7'], ...comun } },
    { name: 'movil-iphone', testMatch: /(ui|usuario)\/.*\.spec\.ts/, use: { ...devices['iPhone 15'], ...comun } },
  ],
});

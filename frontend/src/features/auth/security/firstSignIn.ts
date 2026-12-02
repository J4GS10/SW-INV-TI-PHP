/**
 * Marks that the first sign-in started with the temporary password, so the second-factor screen
 * can keep counting («Paso 2 de 3»). Per-tab convenience only: without storage it counts from 1.
 */
const KEY = 'inv_primer_ingreso_clave';

export function markPasswordStepDone(): void {
  try { window.sessionStorage.setItem(KEY, '1'); } catch { /* sin almacenamiento: cuenta desde 1 */ }
}

export function passwordStepDone(): boolean {
  try { return window.sessionStorage.getItem(KEY) === '1'; } catch { return false; }
}

export function clearFirstSignIn(): void {
  try { window.sessionStorage.removeItem(KEY); } catch { /* nada que limpiar */ }
}

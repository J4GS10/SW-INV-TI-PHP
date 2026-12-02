import { describe, expect, it } from 'vitest';
import {
  checkPassword, DEFAULT_PASSWORD_POLICY, generateStrongPassword, hasRepeatedRun, hasSequence, meetsPolicy,
} from './password';

// Mismas reglas que backend/api/src/Seguridad/PoliticaContrasenas.php: lo que la lista marca en verde, el servidor lo acepta.
describe('reglas de contraseña', () => {
  it('acepta la clave de las pruebas', () => {
    expect(meetsPolicy('Bodega7Norte', DEFAULT_PASSWORD_POLICY, 'rt_admin1')).toBe(true);
  });

  it('rechaza 4 caracteres iguales seguidos, no 3', () => {
    expect(hasRepeatedRun('Claveeee12')).toBe(true);
    expect(hasRepeatedRun('Claveee123x')).toBe(false);
    expect(meetsPolicy('Xaaaa98765Q', DEFAULT_PASSWORD_POLICY)).toBe(false);
  });

  it('rechaza secuencias de 4 en números, letras y teclado, en ambos sentidos', () => {
    expect(hasSequence('Clave1234')).toBe(true);
    expect(hasSequence('xDCBAx')).toBe(true);
    expect(hasSequence('mi-QWER-x')).toBe(true);
    expect(hasSequence('Bodega7Norte')).toBe(false);
    expect(hasSequence('abc-123')).toBe(false);
  });

  it('rechaza el nombre de usuario solo si se conoce y tiene 3 caracteres o más', () => {
    expect(meetsPolicy('Jperez2026x', DEFAULT_PASSWORD_POLICY, 'jperez')).toBe(false);
    expect(meetsPolicy('Jperez2026x', DEFAULT_PASSWORD_POLICY)).toBe(true);
    expect(checkPassword('Jperez2026x', DEFAULT_PASSWORD_POLICY, 'jp').some((c) => c.rule === 'no_username')).toBe(false);
  });

  it('con la clave vacía nada aparece cumplido', () => {
    expect(checkPassword('', DEFAULT_PASSWORD_POLICY, 'usuario').every((c) => !c.ok)).toBe(true);
  });

  it('la clave generada siempre cumple todas las reglas', () => {
    for (let i = 0; i < 200; i += 1) {
      expect(meetsPolicy(generateStrongPassword(), DEFAULT_PASSWORD_POLICY)).toBe(true);
    }
  });
});

import { describe, expect, it } from 'vitest';
import { NAVIGATION_ITEMS } from '../router/navigation';
import type { ExtraFunction, UserRole } from '../types/auth';
import { canReach, EXTRA_FUNCTIONS, functionsForRole, permissionsFor } from './roles';

const menu = (role: UserRole, functions: ExtraFunction[] = []) =>
  NAVIGATION_ITEMS.filter((n) => canReach({ role, functions }, n.allowedRoles, n.functions)).map((n) => n.path);

describe('additional functions', () => {
  it('are never offered to administration, audit or scanner accounts', () => {
    for (const role of ['SUPER_ADMIN', 'ADMIN_SEGURIDAD', 'ADMIN_TI', 'AUDITOR', 'ESCANER'] as const) expect(functionsForRole(role)).toEqual([]);
  });

  it('open their screen and nothing else', () => {
    expect(menu('TECNICO', ['APPROVE_REQUESTS']).filter((p) => !menu('TECNICO').includes(p))).toEqual(['/aprobaciones']);
    expect(menu('CONSULTA', ['REGISTER_EMPLOYEES']).filter((p) => !menu('CONSULTA').includes(p))).toEqual(['/empleados']);
    expect(menu('COMPRAS', ['VIEW_INVENTORY'])).toContain('/activos');
  });

  it('never open accounts, settings or audit', () => {
    for (const [f, roles] of Object.entries(EXTRA_FUNCTIONS)) for (const role of roles) {
      const added = menu(role, [f as ExtraFunction]).filter((p) => !menu(role).includes(p));
      expect(added.filter((p) => /usuarios|auditoria|seguridad|estado|importar/.test(p))).toEqual([]);
    }
  });

  it('do not turn the account into an inventory administrator', () => {
    const p = permissionsFor('TECNICO', functionsForRole('TECNICO'));
    expect(p).toMatchObject({ canRegisterAssets: true, canManageModels: true, canApprove: true, canExport: true, canAdminInventory: false, canExportControl: false, canSeeCosts: false });
    expect(permissionsFor('TECNICO')).toMatchObject({ canRegisterAssets: false, canManageModels: false, canApprove: false, canExport: false });
  });
});

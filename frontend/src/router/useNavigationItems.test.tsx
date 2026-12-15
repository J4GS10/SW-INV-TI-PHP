import { renderHook, waitFor } from '@testing-library/react';
import { beforeEach, expect, test, vi } from 'vitest';

const { me, session } = vi.hoisted(() => ({ me: vi.fn(), session: { user: null as { sub: string; role: string; exp: number } | null } }));
vi.mock('../features/auth/authService', () => ({ authService: { me } }));
vi.mock('../context/auth-context', () => ({ useAuth: () => session }));

import { useNavigationItems } from './useNavigationItems';

const QUALITY = '/calidad-datos';
const as = (role: string) => { session.user = { sub: 'u', role, exp: 0 }; return renderHook(() => useNavigationItems()); };
const paths = (r: ReturnType<typeof as>) => r.result.current.map((n) => n.path);

beforeEach(() => me.mockReset());

test('Compras sees data quality only with every site: without them it has nothing to merge', async () => {
  me.mockResolvedValue({ scope: { global: false } });
  const limited = as('COMPRAS');
  await waitFor(() => expect(me).toHaveBeenCalledTimes(1));
  expect(paths(limited)).not.toContain(QUALITY);
  expect(paths(limited)).toContain('/compras/proveedores');

  me.mockResolvedValue({ scope: { global: true } });
  const all = as('COMPRAS');
  await waitFor(() => expect(paths(all)).toContain(QUALITY));
});

test('the menus share one question per session, and the other roles do not ask', async () => {
  me.mockResolvedValue({ scope: { global: true } });
  const first = as('COMPRAS');
  const second = renderHook(() => useNavigationItems());
  await waitFor(() => expect(paths(second)).toContain(QUALITY));
  expect(paths(first)).toContain(QUALITY);
  expect(me).toHaveBeenCalledTimes(1);
  expect(paths(as('TECNICO'))).toContain(QUALITY);
  expect(paths(as('CONSULTA'))).not.toContain(QUALITY);
  expect(me).toHaveBeenCalledTimes(1);
});

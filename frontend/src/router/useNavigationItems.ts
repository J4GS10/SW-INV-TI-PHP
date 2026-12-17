import { useMemo } from 'react';
import { useAuth } from '../context/auth-context';
import { useGlobalScope } from '../hooks/useGlobalScope';
import { canReach } from '../utils/roles';
import { NAVIGATION_ITEMS, type NavItem } from './navigation';

/** The screens where this person has something to do: by role and, for the few that need it, by global scope. */
export function useNavigationItems(): NavItem[] {
  const { user } = useAuth();
  const role = user?.role;
  const global = useGlobalScope(!!role && NAVIGATION_ITEMS.some((n) => n.globalScopeFor?.includes(role)));
  return useMemo(() => (role
    ? NAVIGATION_ITEMS.filter((n) => canReach(user, n.allowedRoles, n.functions) && (global || !n.globalScopeFor?.includes(role)))
    : []), [user, role, global]);
}

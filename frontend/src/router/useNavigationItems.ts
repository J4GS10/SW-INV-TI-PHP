import { useMemo } from 'react';
import { useAuth } from '../context/auth-context';
import { useGlobalScope } from '../hooks/useGlobalScope';
import { NAVIGATION_ITEMS, type NavItem } from './navigation';

/** The screens where this person has something to do: by role and, for the few that need it, by global scope. */
export function useNavigationItems(): NavItem[] {
  const role = useAuth().user?.role;
  const global = useGlobalScope(!!role && NAVIGATION_ITEMS.some((n) => n.globalScopeFor?.includes(role)));
  return useMemo(() => (role
    ? NAVIGATION_ITEMS.filter((n) => n.allowedRoles.includes(role) && (global || !n.globalScopeFor?.includes(role)))
    : []), [role, global]);
}

import { useEffect, useState } from 'react';
import { authService } from '../features/auth/authService';

/**
 * Whether this account sees every site, for actions that only make sense with all of them (merging people).
 * False until it is known, and whenever the role does not need it (`enabled`): the action is simply not shown.
 */
export function useGlobalScope(enabled: boolean): boolean {
  const [global, setGlobal] = useState(false);
  useEffect(() => {
    if (!enabled) return;
    let alive = true;
    authService.me()
      .then((me: { scope?: { global?: boolean } }) => { if (alive) setGlobal(me.scope?.global === true); })
      .catch(() => { if (alive) setGlobal(false); });
    return () => { alive = false; };
  }, [enabled]);
  return enabled && global;
}

import { useEffect, useState } from 'react';
import { authService } from '../features/auth/authService';
import type { User } from '../types/auth';
import { useAuth } from '../context/auth-context';

/** One question per session: every menu and screen shares the answer. A renewed token is a new user, and asks again. */
const asked = new WeakMap<User, Promise<boolean>>();

const scopeOf = (user: User): Promise<boolean> => {
  const known = asked.get(user);
  if (known) return known;
  const answer = authService.me().then((me: { scope?: { global?: boolean } }) => me.scope?.global === true);
  asked.set(user, answer);
  answer.catch(() => asked.delete(user));
  return answer;
};

/**
 * Whether this account sees every site, for actions that only make sense with all of them (merging people).
 * False until it is known, and whenever the role does not need it (`enabled`): the action is simply not shown.
 */
export function useGlobalScope(enabled: boolean): boolean {
  const { user } = useAuth();
  const [global, setGlobal] = useState(false);
  useEffect(() => {
    if (!enabled || !user) return undefined;
    let alive = true;
    scopeOf(user).then((all) => { if (alive) setGlobal(all); }).catch(() => { if (alive) setGlobal(false); });
    return () => { alive = false; };
  }, [enabled, user]);
  return enabled && global;
}

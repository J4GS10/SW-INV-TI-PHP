import { useCallback, useState, type ReactNode } from 'react';

import { apiCache } from '../../api/cache';
import { usePermissions } from '../../hooks/usePermissions';
import type { PersonaResumen } from '../../types/users';
import { PersonDialog } from './PersonDialog';

export interface InlinePersonCreate {
  /** Only who may create people sees the option (the server checks it as well). */
  canCreate: boolean;
  /** Opens the short form on top, with what was typed in the selector as the name. */
  open: (typed: string) => void;
  /** Render it next to the selector's form: it lives outside the selector, so it survives its list closing. */
  dialog: ReactNode;
}

/**
 * Creates the missing person from a selector without leaving the form below: same dialog and rules as
 * Personas (department, position, site in scope, suggested e-mail, duplicates warned). The new person —
 * or the existing one the user picks from the duplicate warning — comes back selected.
 */
export function useInlinePersonCreate(onCreated: (persona: PersonaResumen) => void): InlinePersonCreate {
  const { canAdminInventory } = usePermissions();
  const [typed, setTyped] = useState<string | null>(null);
  const open = useCallback((text: string) => setTyped(text.trim()), []);
  const dialog = canAdminInventory ? (
    <PersonDialog
      open={typed !== null}
      initialName={typed ?? ''}
      onClose={() => setTyped(null)}
      onCreated={(persona) => { apiCache.clear(); onCreated(persona); }}
      onUseExisting={(persona) => { setTyped(null); onCreated(persona); }}
    />
  ) : null;
  return { canCreate: canAdminInventory, open, dialog };
}

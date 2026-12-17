import { useCallback, useState, type ReactNode } from 'react';

import { usePermissions } from '../../hooks/usePermissions';
import { AreaQuickDialog, type AreaWithPath } from './AreaQuickDialog';

export interface InlineAreaCreate {
  /** Only who may create areas sees the option (the server checks it as well). */
  canCreate: boolean;
  /** Opens the short form on top; `site` proposes where (e.g. the person's site). */
  open: (typed: string, site?: number | null) => void;
  /** Render it next to the selector's form: it lives outside the selector, so it survives its list closing. */
  dialog: ReactNode;
}

/** Creates the missing area from a selector without leaving the form below; the new area comes back selected. */
export function useInlineAreaCreate(onCreated: (area: AreaWithPath) => void): InlineAreaCreate {
  const { canManageLocations } = usePermissions();
  const [request, setRequest] = useState<{ typed: string; site: number | null } | null>(null);
  const open = useCallback((typed: string, site?: number | null) => setRequest({ typed: typed.trim(), site: site ?? null }), []);
  const dialog = canManageLocations ? (
    <AreaQuickDialog
      open={request !== null}
      initialName={request?.typed}
      defaultSite={request?.site}
      onClose={() => setRequest(null)}
      onCreated={onCreated}
    />
  ) : null;
  return { canCreate: canManageLocations, open, dialog };
}

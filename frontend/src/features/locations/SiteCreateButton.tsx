import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { announceNewSite } from '../../hooks/useSedes';
import { useGlobalScope } from '../../hooks/useGlobalScope';
import { usePermissions } from '../../hooks/usePermissions';
import { InlineCreateButton } from '../../components/ui/InlineCreateButton';
import { SiteQuickDialog } from './SiteQuickDialog';

/** «+ New site» under any site selector. Sites are shared: only who sees them all creates them (the server checks it as well). */
export const SiteCreateButton = ({ onCreated }: { onCreated: (siteId: number) => void }) => {
  const { t } = useTranslation();
  const { canAdminInventory } = usePermissions();
  const global = useGlobalScope(canAdminInventory);
  const [open, setOpen] = useState(false);
  if (!canAdminInventory || !global) return null;
  return (<>
    <InlineCreateButton label={t('inline_create.site_new')} onClick={() => setOpen(true)}/>
    <SiteQuickDialog open={open} onClose={() => setOpen(false)} onCreated={(id) => { announceNewSite(); onCreated(id); }}/>
  </>);
};

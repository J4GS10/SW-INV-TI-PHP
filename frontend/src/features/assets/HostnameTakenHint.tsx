import { useEffect, useState } from 'react';
import { Button } from '@mui/material';
import { useTranslation } from 'react-i18next';
import type { Activo } from '../../types/inventory';
import { assetService } from './assetService';
import { HostnameSwapDialog } from './HostnameSwapDialog';

interface Props {
  asset: Activo;
  /** The name that another asset already has. */
  hostname: string;
  onSwapped: (asset: Activo) => void;
}

/** Offers the exchange when the wanted hostname belongs to another asset the person can see; otherwise, nothing. */
export const HostnameTakenHint = ({ asset, hostname, onSwapped }: Props) => {
  const { t } = useTranslation();
  const [found, setFound] = useState<{ name: string; owner: Activo | null } | null>(null);
  const [open, setOpen] = useState(false);
  const name = hostname.trim().toUpperCase();

  useEffect(() => {
    let alive = true;
    assetService.searchActivos({ q: name, per_page: 50 })
      .then((r) => {
        const owner = r.items.find((a) => a.ACT_Activo !== asset.ACT_Activo && !a.ACT_Baja_Fecha && a.ACT_Hostname?.trim().toUpperCase() === name) ?? null;
        if (alive) setFound({ name, owner });
      })
      // Without the owner there is nothing to offer: the field already says the name is taken.
      .catch(() => { if (alive) setFound({ name, owner: null }); });
    return () => { alive = false; };
  }, [name, asset.ACT_Activo]);

  const owner = found?.name === name ? found.owner : null;
  if (!owner) return null;
  return (
    <>
      <Button size="small" onClick={() => setOpen(true)} sx={{ alignSelf: 'flex-start' }}>
        {t('hostname_swap.offer', { code: owner.ACT_Codigo_Interno })}
      </Button>
      {open && <HostnameSwapDialog asset={asset} initialOther={owner} onClose={(updated) => { setOpen(false); if (updated) onSwapped(updated); }} />}
    </>
  );
};

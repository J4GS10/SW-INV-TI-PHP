import { useCallback, useEffect, useState } from 'react';
import { Box, Button, Chip, IconButton, Stack, Tooltip, Typography } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import EditIcon from '@mui/icons-material/Edit';
import LanIcon from '@mui/icons-material/LanOutlined';
import PhoneIcon from '@mui/icons-material/PhoneOutlined';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { SectionCard } from '../../components/ui';
import { useConfirm } from '../../components/confirm-context';
import { getApiErrorMessage } from '../../api/errors';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { extensionService, type Extension } from '../extensions/extensionService';
import { InterfaceDialog } from './InterfaceDialog';
import { networkService, type NetworkInterface } from './networkService';

interface Props {
  assetId: string;
  /** The class of the asset has a network identity; without it, the section shows only if something is registered. */
  expected: boolean;
  canEdit: boolean;
}

/** The network cards of a device, with their MAC and address, and the phone extension it carries. */
export const NetworkSection = ({ assetId, expected, canEdit }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const confirm = useConfirm();
  const tick = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.catalogos] });
  const [items, setItems] = useState<NetworkInterface[] | null>(null);
  const [extensions, setExtensions] = useState<Extension[]>([]);
  const [failed, setFailed] = useState(false);
  const [editing, setEditing] = useState<NetworkInterface | null | undefined>(undefined);

  const load = useCallback(() => Promise.all([networkService.ofAsset(assetId), extensionService.list({ asset_id: assetId })])
    .then(([cards, phones]) => {
      setItems(cards);
      setExtensions(phones);
      setFailed(false);
    })
    .catch(() => setFailed(true)), [assetId]);
  useEffect(() => { void load(); }, [load, tick]);

  const remove = async (item: NetworkInterface) => {
    if (!(await confirm({ message: t('network.remove_confirm', { name: item.mac ?? item.ip ?? '' }), destructive: true }))) return;
    try {
      await networkService.remove(item.id);
      await load();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    }
  };

  if (!expected && !items?.length && extensions.length === 0) return null;

  return (
    <SectionCard title={t('network.section_title')} subtitle={t('network.section_help')} icon={<LanIcon fontSize="small"/>}
      actions={canEdit ? <Button size="small" startIcon={<AddIcon/>} onClick={() => setEditing(null)}>{t('network.add')}</Button> : undefined}>
      {failed && <Typography variant="body2" color="error">{t('common.error_loading')}</Typography>}
      {!failed && items?.length === 0 && <Typography variant="body2" color="text.secondary">{t('network.empty_asset')}</Typography>}
      <Stack spacing={1}>
        {items?.map((i) => (
          <Stack key={i.id} direction="row" spacing={1} alignItems="center" useFlexGap flexWrap="wrap">
            <Chip size="small" variant="outlined" label={t(`network.kinds.${i.kind}`)}/>
            <Typography variant="body2" sx={{ fontFamily: 'monospace' }}>{i.mac ?? '—'}</Typography>
            <Typography variant="body2" color="text.secondary">{i.ip ? `${i.ip} · ${t(`network.ip_modes.${i.ip_mode}`)}` : t('network.ip_modes.DHCP')}</Typography>
            {i.out_of_range && <Chip size="small" color="warning" label={t('network.out_of_range')}/>}
            {i.previous_ip && <Chip size="small" label={t('network.previous_ip', { ip: i.previous_ip })}/>}
            {i.notes && <Typography variant="caption" color="text.secondary">{i.notes}</Typography>}
            <Box sx={{ flex: 1 }}/>
            {canEdit && (<>
                <Tooltip title={t('common.edit')}><IconButton size="small" aria-label={t('common.edit')} onClick={() => setEditing(i)}><EditIcon fontSize="small"/></IconButton></Tooltip>
                <Tooltip title={t('common.delete')}><IconButton size="small" aria-label={t('common.delete')} onClick={() => { void remove(i); }}><DeleteIcon fontSize="small"/></IconButton></Tooltip>
              </>)}
          </Stack>
        ))}
        {extensions.map((x) => (
          <Stack key={`x${x.id}`} direction="row" spacing={1} alignItems="center">
            <PhoneIcon fontSize="small" color="action"/>
            <Typography variant="body2">{t('extensions.of_asset', { number: x.number, owner: [x.position, x.area].filter(Boolean).join(' · ') })}</Typography>
          </Stack>
        ))}
      </Stack>
      {editing !== undefined && (
        <InterfaceDialog assetId={assetId} item={editing} onClose={() => setEditing(undefined)} onSaved={() => { setEditing(undefined); void load(); }}/>
      )}
    </SectionCard>
  );
};

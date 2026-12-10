import { useEffect, useState } from 'react';
import { Autocomplete, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, Stack, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { Dialog } from '../../components/ui/Dialog';
import type { Activo } from '../../types/inventory';
import { assetService } from './assetService';

interface Props {
  asset: Activo;
  /** The asset that already has the wanted name; without it, the person looks for one. */
  initialOther?: Activo | null;
  /** Mount the dialog only while it is open. `asset` comes back with its new hostname, or null when cancelled. */
  onClose: (asset: Activo | null) => void;
}

const SEARCH_DELAY_MS = 300;

/** Two assets in service exchange their hostnames in one step, after seeing how each one ends up. */
export const HostnameSwapDialog = ({ asset, initialOther = null, onClose }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [other, setOther] = useState<Activo | null>(initialOther);
  const [options, setOptions] = useState<Activo[]>(initialOther ? [initialOther] : []);
  const [text, setText] = useState('');
  const [searching, setSearching] = useState(false);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    const q = text.trim();
    if (q.length < 2) return undefined;
    let alive = true;
    const timer = window.setTimeout(() => {
      setSearching(true);
      assetService.searchActivos({ q, per_page: 20 })
        .then((r) => { if (alive) setOptions(r.items.filter((a) => a.ACT_Activo !== asset.ACT_Activo && !a.ACT_Baja_Fecha)); })
        .catch((err: unknown) => { if (alive) enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' }); })
        .finally(() => { if (alive) setSearching(false); });
    }, SEARCH_DELAY_MS);
    return () => { alive = false; window.clearTimeout(timer); };
  }, [text, asset.ACT_Activo, enqueueSnackbar, t]);

  const none = t('assets.table.no_host');
  const nothingToSwap = !!other && !asset.ACT_Hostname && !other.ACT_Hostname;

  const swap = async () => {
    if (!other) return;
    setSaving(true);
    try {
      const result = await assetService.swapHostname(asset, other);
      enqueueSnackbar(t('hostname_swap.done'), { variant: 'success' });
      onClose(result.asset);
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
      setSaving(false);
    }
  };

  return (
    <Dialog open onClose={saving ? undefined : () => onClose(null)} maxWidth="sm" fullWidth>
      <DialogTitle>{t('hostname_swap.title')}</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ mt: 1 }}>
          <Typography variant="body2" color="text.secondary">{t('hostname_swap.help')}</Typography>
          <Autocomplete
            options={options}
            value={other}
            loading={searching}
            filterOptions={(all) => all}
            onChange={(_e, value) => setOther(value)}
            onInputChange={(_e, value, reason) => { if (reason === 'input') setText(value); }}
            getOptionLabel={(a) => `${a.ACT_Codigo_Interno} · ${a.ACT_Hostname || none}`}
            isOptionEqualToValue={(a, b) => a.ACT_Activo === b.ACT_Activo}
            noOptionsText={t('common.type_to_search')}
            renderInput={(params) => <TextField {...params} required autoFocus={!initialOther} label={t('hostname_swap.other')} />}
          />
          {other && (
            <Stack spacing={0.5} role="status">
              {[{ device: asset, next: other.ACT_Hostname }, { device: other, next: asset.ACT_Hostname }].map(({ device, next }) => (
                <Typography key={device.ACT_Activo} variant="body2" sx={{ overflowWrap: 'anywhere' }}>
                  <b>{device.ACT_Codigo_Interno}</b>: {device.ACT_Hostname || none} → <b>{next || none}</b>
                </Typography>
              ))}
            </Stack>
          )}
          {nothingToSwap && <Typography variant="body2" color="error">{t('api_errors.HOSTNAME_SWAP_WITHOUT_NAMES')}</Typography>}
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" onClick={() => onClose(null)} disabled={saving}>{t('common.cancel')}</Button>
        <Button variant="contained" onClick={() => { void swap(); }} disabled={!other || nothingToSwap || saving}>
          {saving ? <CircularProgress size={20} /> : t('hostname_swap.confirm')}
        </Button>
      </DialogActions>
    </Dialog>
  );
};

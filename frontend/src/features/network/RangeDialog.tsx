import { useState } from 'react';
import { Button, CircularProgress, DialogActions, DialogContent, DialogTitle, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { SedeField } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { useSedes } from '../../hooks/useSedes';
import { networkService, type NetworkRange } from './networkService';

/** Adds or corrects an address range of a site. Mount it only while it is open. */
export const RangeDialog = ({ range, onClose, onSaved }: { range: NetworkRange | null; onClose: () => void; onSaved: () => void }) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { sedes, loading, unica } = useSedes(!range);
  const [chosen, setChosen] = useState<number | ''>('');
  const [form, setForm] = useState({ name: range?.name ?? '', cidr: range?.cidr ?? '', vlan: range?.vlan?.toString() ?? '', notes: range?.notes ?? '' });
  const [saving, setSaving] = useState(false);
  const set = (patch: Partial<typeof form>) => setForm((f) => ({ ...f, ...patch }));
  const site = range?.site_id ?? (chosen === '' ? unica?.SED_Sede ?? '' : chosen);
  const vlan = form.vlan.trim() === '' ? null : Number(form.vlan);
  const vlanWrong = vlan !== null && !(Number.isInteger(vlan) && vlan >= 1 && vlan <= 4094);
  const valid = site !== '' && form.name.trim() !== '' && form.cidr.includes('/') && !vlanWrong;

  const save = async () => {
    if (site === '') return;
    setSaving(true);
    const input = { name: form.name.trim(), cidr: form.cidr.trim(), vlan, notes: form.notes.trim() || null };
    try {
      if (range) await networkService.updateRange(range.id, { ...input, row_version: range.row_version });
      else await networkService.createRange(site, input);
      enqueueSnackbar(t('network.range_saved'), { variant: 'success' });
      onSaved();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onClose={saving ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t(range ? 'network.range_edit' : 'network.range_new')}</DialogTitle>
      <DialogContent>
        <Stack spacing={2} sx={{ mt: 1 }}>
          {range ? <TextField label={t('scope.sede')} value={range.site} disabled/> : <SedeField required value={site} onChange={setChosen} sedes={sedes} loading={loading}/>}
          <TextField required label={t('network.range_name')} value={form.name} onChange={(e) => set({ name: e.target.value })} helperText={t('network.range_name_help')} slotProps={{ htmlInput: { maxLength: 80 } }}/>
          <TextField required label={t('network.cidr')} value={form.cidr} onChange={(e) => set({ cidr: e.target.value })} placeholder="192.168.1.0/24" helperText={t('network.cidr_help')} slotProps={{ htmlInput: { maxLength: 49 } }}/>
          <TextField label={t('network.vlan')} value={form.vlan} onChange={(e) => set({ vlan: e.target.value })} error={vlanWrong} helperText={t('network.vlan_help')} slotProps={{ htmlInput: { inputMode: 'numeric', maxLength: 4 } }}/>
          <TextField label={t('network.notes')} value={form.notes} onChange={(e) => set({ notes: e.target.value })} slotProps={{ htmlInput: { maxLength: 200 } }}/>
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" onClick={onClose} disabled={saving}>{t('common.cancel')}</Button>
        <Button variant="contained" onClick={() => { void save(); }} disabled={!valid || saving}>{saving ? <CircularProgress size={20}/> : t('common.save')}</Button>
      </DialogActions>
    </Dialog>
  );
};

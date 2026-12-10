import { useState } from 'react';
import { Alert, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, MenuItem, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { FORMAT_EXAMPLES, formatProblem } from '../../utils/specFormats';
import { INTERFACE_KINDS, IP_MODES, networkService, type InterfaceInput, type InterfaceKind, type IpMode, type NetworkInterface } from './networkService';

interface Props {
  assetId: string;
  /** Editing this one; without it, a new one. Mount the dialog only while it is open. */
  item: NetworkInterface | null;
  onClose: () => void;
  onSaved: () => void;
}

/** One network card of a device: its MAC and how it gets its address. */
export const InterfaceDialog = ({ assetId, item, onClose, onSaved }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [form, setForm] = useState({ kind: item?.kind ?? 'ETHERNET' as InterfaceKind, mac: item?.mac ?? '', ip_mode: item?.ip_mode ?? 'DHCP' as IpMode,
    ip: item?.ip ?? '', notes: item?.notes ?? '' });
  const [saving, setSaving] = useState(false);
  const set = (patch: Partial<typeof form>) => setForm((f) => ({ ...f, ...patch }));

  const dynamic = form.ip_mode === 'DHCP';
  // A fixed address may belong to a device whose MAC is unknown; the other two ways start from the MAC.
  const macRequired = form.ip_mode !== 'STATIC';
  const macProblem = formatProblem('MAC', form.mac);
  const ipProblem = dynamic ? null : formatProblem('IP', form.ip);
  const valid = !macProblem && !ipProblem && (!macRequired || form.mac.trim() !== '') && (dynamic || form.ip.trim() !== '');

  const save = async () => {
    setSaving(true);
    const input: InterfaceInput = { kind: form.kind, mac: form.mac.trim() || null, ip_mode: form.ip_mode, ip: dynamic ? null : form.ip.trim(), notes: form.notes.trim() || null };
    try {
      const saved = item ? await networkService.update(item.id, { ...input, row_version: item.row_version }) : await networkService.add(assetId, input);
      if (saved.out_of_range) enqueueSnackbar(t('network.saved_out_of_range', { ip: saved.ip }), { variant: 'warning' });
      else enqueueSnackbar(t('network.saved'), { variant: 'success' });
      onSaved();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onClose={saving ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t(item ? 'network.edit_title' : 'network.new_title')}</DialogTitle>
      <DialogContent>
        {item?.previous_ip && <Alert severity="info" sx={{ mb: 2 }}>{t('network.previous_ip_help', { ip: item.previous_ip })}</Alert>}
        <Stack spacing={2} sx={{ mt: 1 }}>
          <TextField select label={t('network.kind')} value={form.kind} onChange={(e) => set({ kind: e.target.value as InterfaceKind })}
            helperText={form.kind === 'ADAPTER' ? t('network.adapter_help') : undefined}>
            {INTERFACE_KINDS.map((k) => <MenuItem key={k} value={k}>{t(`network.kinds.${k}`)}</MenuItem>)}
          </TextField>
          <TextField autoFocus required={macRequired} label={t('network.mac')} value={form.mac} onChange={(e) => set({ mac: e.target.value })} placeholder={FORMAT_EXAMPLES.MAC}
            error={!!macProblem} helperText={macProblem ? t(`goods_receipt.errors.${macProblem}`) : t('network.mac_help')} slotProps={{ htmlInput: { maxLength: 40 } }}/>
          <TextField select label={t('network.ip_mode')} value={form.ip_mode} onChange={(e) => set({ ip_mode: e.target.value as IpMode })} helperText={t(`network.ip_modes_help.${form.ip_mode}`)}>
            {IP_MODES.map((m) => <MenuItem key={m} value={m}>{t(`network.ip_modes.${m}`)}</MenuItem>)}
          </TextField>
          {!dynamic && (<TextField required label={t('network.ip')} value={form.ip} onChange={(e) => set({ ip: e.target.value })} placeholder={FORMAT_EXAMPLES.IP}
              error={!!ipProblem} helperText={ipProblem ? t(`goods_receipt.errors.${ipProblem}`) : undefined} slotProps={{ htmlInput: { maxLength: 45 } }}/>)}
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

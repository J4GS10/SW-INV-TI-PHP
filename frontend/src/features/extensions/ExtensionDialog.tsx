import { useEffect, useState } from 'react';
import { Alert, Autocomplete, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { SedeField } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useSedes } from '../../hooks/useSedes';
import { assetService } from '../assets/assetService';
import { movementService } from '../operations/movementService';
import { extensionService, type Extension, type ExtensionInput } from './extensionService';

type AreaOption = { id: number; label: string; site: number | null };
type PhoneOption = { id: string; code: string };

/** Adds or corrects an extension. The phone can change; the extension stays with its area or position. Mount it only while open. */
export const ExtensionDialog = ({ extension, onClose, onSaved }: { extension: Extension | null; onClose: () => void; onSaved: () => void }) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { sedes, loading, unica } = useSedes(!extension);
  const [chosen, setChosen] = useState<number | ''>('');
  const site = extension?.site_id ?? (chosen === '' ? unica?.SED_Sede ?? '' : chosen);
  const [form, setForm] = useState({ number: extension?.number ?? '', position: extension?.position ?? '', notes: extension?.notes ?? '' });
  const [areaId, setAreaId] = useState<number | null>(extension?.area_id ?? null);
  const [areas, setAreas] = useState<AreaOption[]>([]);
  const [phone, setPhone] = useState<PhoneOption | null>(extension?.asset_id ? { id: extension.asset_id, code: extension.asset_code ?? '' } : null);
  const [phones, setPhones] = useState<PhoneOption[]>([]);
  const [text, setText] = useState('');
  const search = useDebouncedValue(text.trim());
  const [saving, setSaving] = useState(false);
  const set = (patch: Partial<typeof form>) => setForm((f) => ({ ...f, ...patch }));

  useEffect(() => {
    let alive = true;
    movementService.getAreas()
      .then((list) => { if (alive) setAreas(list.map((a) => ({ id: a.ARE_Area, label: a.ruta, site: a.SED_Sede ?? null }))); })
      .catch(() => { if (alive) setAreas([]); });
    return () => { alive = false; };
  }, []);

  useEffect(() => {
    let alive = true;
    const request = search.length < 2 || site === '' ? Promise.resolve([]) : assetService.searchActivos({ q: search, per_page: 30 })
      .then((r) => r.items.filter((a) => a.SED_Sede === site).map((a) => ({ id: a.ACT_Activo, code: a.ACT_Codigo_Interno }))).catch(() => []);
    void request.then((found) => { if (alive) setPhones(found); });
    return () => { alive = false; };
  }, [search, site]);

  const numberWrong = form.number !== '' && !/^\d{2,10}$/.test(form.number);
  const ownerMissing = areaId === null && form.position.trim() === '';
  const valid = site !== '' && form.number !== '' && !numberWrong && !ownerMissing;

  const save = async () => {
    if (site === '') return;
    setSaving(true);
    const input: ExtensionInput = { number: form.number, area_id: areaId, position: form.position.trim() || null, asset_id: phone?.id ?? null, notes: form.notes.trim() || null };
    try {
      if (extension) await extensionService.update(extension.id, { ...input, row_version: extension.row_version });
      else await extensionService.create(site, input);
      enqueueSnackbar(t('extensions.saved', { number: form.number }), { variant: 'success' });
      onSaved();
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onClose={saving ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t(extension ? 'extensions.edit_title' : 'extensions.new_title')}</DialogTitle>
      <DialogContent>
        <Alert severity="info" sx={{ mb: 2 }}>{t('extensions.form_help')}</Alert>
        <Stack spacing={2}>
          {extension ? <TextField label={t('scope.sede')} value={extension.site} disabled/>
            : <SedeField required value={site} onChange={(v) => { setChosen(v); setAreaId(null); setPhone(null); }} sedes={sedes} loading={loading}/>}
          <TextField required autoFocus label={t('extensions.number')} value={form.number} onChange={(e) => set({ number: e.target.value.trim() })} error={numberWrong}
            helperText={t('extensions.number_help')} slotProps={{ htmlInput: { inputMode: 'numeric', maxLength: 10 } }}/>
          <Autocomplete options={areas.filter((a) => a.site === site)} value={areas.find((a) => a.id === areaId) ?? null} onChange={(_, a) => setAreaId(a?.id ?? null)} disabled={site === ''}
            isOptionEqualToValue={(a, b) => a.id === b.id} getOptionKey={(a) => a.id} renderInput={(params) => <TextField {...params} label={t('extensions.area')}/>}/>
          <TextField label={t('extensions.position')} value={form.position} onChange={(e) => set({ position: e.target.value })} helperText={t('extensions.position_help')} slotProps={{ htmlInput: { maxLength: 100 } }}/>
          <Autocomplete options={phones} value={phone} filterOptions={(all) => all} onChange={(_, v) => setPhone(v)} onInputChange={(_, v) => setText(v)} disabled={site === ''}
            getOptionLabel={(p) => p.code} isOptionEqualToValue={(a, b) => a.id === b.id} noOptionsText={t(search.length < 2 ? 'goods_receipt.replaced_type' : 'common.no_records')}
            renderInput={(params) => <TextField {...params} label={t('extensions.phone')} helperText={t('extensions.phone_help')}/>}/>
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

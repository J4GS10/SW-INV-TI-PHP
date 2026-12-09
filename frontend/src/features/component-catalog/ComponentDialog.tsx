import { useEffect, useMemo, useState } from 'react';
import { Alert, Autocomplete, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { componentService, existingComponentId, type CatalogComponent, type ComponentInput } from './componentService';

interface Props {
  open: boolean;
  specificationType: number;
  specificationName: string;
  /** The catalog of that type: its makers and families are offered as they are already written. */
  catalog: CatalogComponent[];
  /** Editing this component; without it, a new one (with `draft` typed in the selector as its family). */
  component?: CatalogComponent | null;
  draft?: string;
  onClose: () => void;
  onSaved: (component: CatalogComponent) => void;
  /** The component already existed (another spelling): the screen picks it instead. */
  onExisting?: (id: number) => void;
}

const empty: ComponentInput = { manufacturer: '', family: '', generation: null, model: null };

/**
 * Adds or corrects a component of the master catalog, one field at a time: maker, family, generation and
 * exact model. Makers and families are offered as they are already written, and the server refuses a second
 * spelling of a component that exists (it names it, and the screen picks that one).
 */
export const ComponentDialog = ({ open, specificationType, specificationName, catalog, component, draft, onClose, onSaved, onExisting }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [form, setForm] = useState<ComponentInput>(empty);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    setForm(component
      ? { manufacturer: component.manufacturer, family: component.family, generation: component.generation, model: component.model }
      : { ...empty, family: draft?.trim() ?? '' });
  }, [open, component, draft]);

  const makers = useMemo(() => [...new Set(catalog.map((c) => c.manufacturer))].sort((a, b) => a.localeCompare(b)), [catalog]);
  const families = useMemo(() => [...new Set(catalog
    .filter((c) => !form.manufacturer || c.manufacturer.toLowerCase() === form.manufacturer.trim().toLowerCase())
    .map((c) => c.family))].sort((a, b) => a.localeCompare(b)), [catalog, form.manufacturer]);
  const valid = form.manufacturer.trim() !== '' && form.family.trim() !== '';
  const set = (patch: Partial<ComponentInput>) => setForm((f) => ({ ...f, ...patch }));

  const save = async () => {
    setSaving(true);
    const input: ComponentInput = { manufacturer: form.manufacturer.trim(), family: form.family.trim(),
      generation: form.generation?.trim() || null, model: form.model?.trim() || null };
    try {
      const saved = component
        ? await componentService.update(component.id, { ...input, row_version: component.row_version })
        : await componentService.create(specificationType, input);
      enqueueSnackbar(t('component_catalog.saved', { name: saved.name }), { variant: 'success' });
      onSaved(saved);
    } catch (err) {
      const existing = existingComponentId(err);
      if (existing !== null && onExisting && !component) {
        enqueueSnackbar(t('component_catalog.already_exists_picked'), { variant: 'info' });
        onExisting(existing);
      } else {
        enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
      }
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={open} onClose={saving ? undefined : onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t(component ? 'component_catalog.edit_title' : 'component_catalog.new_title', { spec: specificationName })}</DialogTitle>
      <DialogContent>
        <Alert severity="info" sx={{ mb: 2 }}>{t('component_catalog.form_help')}</Alert>
        {component && component.assets + component.models > 0 && (
          <Alert severity="warning" sx={{ mb: 2 }}>{t('component_catalog.rename_warning', { assets: component.assets, models: component.models })}</Alert>
        )}
        <Stack spacing={2}>
          <Autocomplete freeSolo options={makers} value={form.manufacturer} inputValue={form.manufacturer}
            onInputChange={(_, v) => set({ manufacturer: v })}
            renderInput={(params) => <TextField {...params} required autoFocus label={t('component_catalog.manufacturer')}
              helperText={t('component_catalog.manufacturer_help')} slotProps={{ htmlInput: { ...params.inputProps, maxLength: 60 } }}/>}/>
          <Autocomplete freeSolo options={families} value={form.family} inputValue={form.family}
            onInputChange={(_, v) => set({ family: v })}
            renderInput={(params) => <TextField {...params} required label={t('component_catalog.family')}
              helperText={t('component_catalog.family_help')} slotProps={{ htmlInput: { ...params.inputProps, maxLength: 60 } }}/>}/>
          <TextField label={t('component_catalog.generation')} value={form.generation ?? ''} onChange={(e) => set({ generation: e.target.value })}
            helperText={t('component_catalog.generation_help')} slotProps={{ htmlInput: { maxLength: 40 } }}/>
          <TextField label={t('component_catalog.model')} value={form.model ?? ''} onChange={(e) => set({ model: e.target.value })}
            helperText={t('component_catalog.model_help')} slotProps={{ htmlInput: { maxLength: 80 } }}/>
        </Stack>
      </DialogContent>
      <DialogActions>
        <Button color="inherit" onClick={onClose} disabled={saving}>{t('common.cancel')}</Button>
        <Button variant="contained" onClick={() => { void save(); }} disabled={!valid || saving}>
          {saving ? <CircularProgress size={20}/> : t('common.save')}
        </Button>
      </DialogActions>
    </Dialog>
  );
};

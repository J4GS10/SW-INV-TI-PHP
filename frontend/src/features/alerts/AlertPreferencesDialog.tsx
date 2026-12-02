import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import {
  Box, Button, Checkbox, CircularProgress, DialogActions, DialogContent, DialogTitle, FormControlLabel,
  Stack, Switch, TextField, Typography,
} from '@mui/material';

import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { alertService, type AlertPreference, type AlertPreferenceChange } from './alertService';

/** Mi cuenta → Notificaciones: qué avisos recibo y por dónde (solo los que mi rol ve). */
export const AlertPreferencesDialog = ({ open, onClose }: { open: boolean; onClose: () => void }) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [items, setItems] = useState<AlertPreference[] | null>(null);
  const [changes, setChanges] = useState<Record<string, AlertPreferenceChange>>({});
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!open) return;
    alertService.preferences().then(setItems).catch((e) => enqueueSnackbar(getApiErrorMessage(e, t('common.error_loading')), { variant: 'error' }));
  }, [open, enqueueSnackbar, t]);

  const value = (p: AlertPreference): AlertPreference => {
    const c = changes[p.kind];
    if (!c) return p;
    if (c.reset) return { ...p, enabled: p.role_default, email: p.role_default, in_app: p.role_default, lead: p.lead_default, custom: false };
    return { ...p, ...c, custom: true } as AlertPreference;
  };

  const change = (p: AlertPreference, patch: Partial<AlertPreferenceChange>) => {
    const current = value(p);
    setChanges((all) => ({
      ...all,
      [p.kind]: { kind: p.kind, enabled: current.enabled, email: current.email, in_app: current.in_app, lead: current.lead, ...patch, reset: false },
    }));
  };

  const save = async () => {
    const list = Object.values(changes);
    if (list.length === 0) { onClose(); return; }
    setSaving(true);
    try {
      setItems(await alertService.savePreferences(list));
      setChanges({});
      enqueueSnackbar(t('alerts.prefs.saved'), { variant: 'success' });
      onClose();
    } catch (e) {
      enqueueSnackbar(getApiErrorMessage(e, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open={open} onClose={onClose} maxWidth="md" fullWidth aria-labelledby="alert-prefs-title">
      <DialogTitle id="alert-prefs-title">{t('alerts.prefs.title')}</DialogTitle>
      <DialogContent dividers>
        <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('alerts.prefs.intro')}</Typography>
        {!items ? (
          <Box sx={{ display: 'flex', justifyContent: 'center', py: 4 }}><CircularProgress aria-label={t('common.loading')} /></Box>
        ) : (
          <Stack divider={<Box sx={{ borderTop: '1px solid', borderColor: 'divider' }} />}>
            {items.map((raw) => {
              const p = value(raw);
              return (
                <Box key={p.kind} sx={{ py: 1.5, display: 'grid', gap: 1, gridTemplateColumns: { xs: '1fr', md: '1fr auto' }, alignItems: 'center' }}>
                  <Box>
                    <FormControlLabel
                      control={<Switch checked={p.enabled} onChange={(e) => change(raw, { enabled: e.target.checked })} />}
                      label={<Typography fontWeight={600}>{t(`alerts.kinds.${p.kind}`)}</Typography>}
                    />
                    <Typography variant="caption" color="text.secondary" sx={{ display: 'block', ml: { xs: 0, sm: 6 } }}>
                      {t(`alerts.kind_help.${p.kind}`)} · {p.custom ? t('alerts.prefs.custom') : t('alerts.prefs.role_default')}
                    </Typography>
                  </Box>
                  {p.enabled && (
                    <Stack direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
                      <FormControlLabel control={<Checkbox checked={p.email} onChange={(e) => change(raw, { email: e.target.checked })} />} label={t('alerts.prefs.email')} />
                      <FormControlLabel control={<Checkbox checked={p.in_app} onChange={(e) => change(raw, { in_app: e.target.checked })} />} label={t('alerts.prefs.in_app')} />
                      {p.lead_max !== null && (
                        <TextField
                          size="small" type="number" sx={{ width: 140 }} label={t('alerts.prefs.lead')}
                          value={p.lead ?? p.lead_default ?? ''}
                          inputProps={{ min: 1, max: p.lead_max, inputMode: 'numeric' }}
                          helperText={t('alerts.prefs.lead_help', { max: p.lead_max })}
                          onChange={(e) => change(raw, { lead: e.target.value === '' ? null : Math.max(1, Math.min(p.lead_max ?? 1, Number(e.target.value))) })}
                        />
                      )}
                      {p.custom && <Button size="small" onClick={() => setChanges((all) => ({ ...all, [p.kind]: { kind: p.kind, reset: true } }))}>{t('alerts.prefs.reset')}</Button>}
                    </Stack>
                  )}
                </Box>
              );
            })}
          </Stack>
        )}
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose}>{t('common.cancel')}</Button>
        <Button variant="contained" onClick={() => void save()} disabled={saving}>{t('common.save')}</Button>
      </DialogActions>
    </Dialog>
  );
};

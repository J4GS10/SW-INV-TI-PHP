import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import {
  Box, Button, Chip, DialogActions, DialogContent, DialogTitle, LinearProgress, MenuItem, Stack, TextField, Typography,
} from '@mui/material';

import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { usePermissions } from '../../hooks/usePermissions';
import type { MotivoRetiro } from '../../types/consumables';
import { formatDate } from '../../utils/dates';
import { alertService, type Cartridge, type PrinterCartridges } from './alertService';

type Action = { kind: 'reading' | 'refill' | 'remove'; cartridge: Cartridge };

/**
 * Cartuchos de una impresora (mejora 11): lo que resta, lo usado y cuándo entró y salió cada uno.
 * Solo aparece en equipos que admiten cartuchos; anotar, recargar y retirar es de TI y técnicos.
 */
export const PrinterCartridgesSection = ({ assetId }: { assetId: string }) => {
  const { t, i18n } = useTranslation();
  const { canOperate } = usePermissions();
  const [data, setData] = useState<PrinterCartridges | null>(null);
  const [action, setAction] = useState<Action | null>(null);

  // Sube con cada cambio en vivo y con cada escritura propia (`refresh`): la sección vuelve a cargar.
  const tick = useLiveTick({ resources: ['cartuchos', 'consumibles'] });
  const [ownChanges, setOwnChanges] = useState(0);
  useEffect(() => {
    let vivo = true;
    alertService.printer(assetId)
      .then((r) => { if (vivo) setData(r); })
      .catch(() => { if (vivo) setData(null); });
    return () => { vivo = false; };
  }, [assetId, tick, ownChanges]);

  if (!data || (data.compatible.length === 0 && data.cartridges.length === 0)) return null;

  const installed = data.cartridges.filter((c) => !c.removed_at);
  const removed = data.cartridges.filter((c) => c.removed_at);

  return (
    <Box sx={{ mb: 3 }}>
      <Typography variant="subtitle1" fontWeight={700}>{t('alerts.cartridges.title')}</Typography>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>
        {t('alerts.cartridges.help')}
        {data.compatible.length > 0 && ` ${t('alerts.cartridges.compatible', { names: data.compatible.map((c) => c.name).join(', ') })}`}
      </Typography>
      {installed.length === 0 && <Typography variant="body2" color="text.secondary">{t('alerts.cartridges.empty')}</Typography>}
      <Stack spacing={1.5}>
        {installed.map((c) => (
          <Box key={c.id} sx={{ p: 1.5, border: '1px solid', borderColor: 'divider', borderRadius: 1.5 }}>
            <Stack direction="row" alignItems="center" spacing={1} flexWrap="wrap" useFlexGap>
              <Typography fontWeight={700} sx={{ flex: 1, minWidth: 160 }}>{c.consumable}</Typography>
              <Chip size="small" variant="outlined" label={t(`alerts.cartridges.types.${c.type}`)} />
              {c.alert_level !== null && <Chip size="small" variant="outlined" label={t('alerts.cartridges.alert_at', { value: c.alert_level })} />}
            </Stack>
            <Stack direction="row" alignItems="center" spacing={1.5} sx={{ my: 1 }}>
              <LinearProgress variant="determinate" value={c.level} sx={{ flex: 1, height: 8, borderRadius: 4 }}
                color={c.alert_level !== null && c.level <= c.alert_level ? 'warning' : 'primary'}
                aria-label={`${t('alerts.cartridges.level')}: ${c.consumable}`} />
              <Typography variant="body2" fontWeight={700} sx={{ minWidth: 48, textAlign: 'right' }}>{c.level} %</Typography>
            </Stack>
            <Typography variant="caption" color="text.secondary" sx={{ display: 'block' }}>
              {t('alerts.cartridges.installed_on', { date: formatDate(c.installed_at, i18n.language) })} · {t('alerts.cartridges.used_total', { value: c.used_total })}
            </Typography>
            <History cartridge={c} />
            {canOperate && (
              <Stack direction="row" spacing={1} sx={{ mt: 1 }} flexWrap="wrap" useFlexGap>
                <Button size="small" variant="outlined" onClick={() => setAction({ kind: 'reading', cartridge: c })}>{t('alerts.cartridges.reading')}</Button>
                {c.type === 'RECARGABLE' && <Button size="small" variant="outlined" onClick={() => setAction({ kind: 'refill', cartridge: c })}>{t('alerts.cartridges.refill')}</Button>}
                <Button size="small" color="warning" onClick={() => setAction({ kind: 'remove', cartridge: c })}>{t('alerts.cartridges.remove')}</Button>
              </Stack>
            )}
          </Box>
        ))}
      </Stack>
      {removed.length > 0 && (
        <Box sx={{ mt: 2 }}>
          <Typography variant="subtitle2" sx={{ mb: 0.5 }}>{t('alerts.cartridges.previous')}</Typography>
          {removed.map((c) => (
            <Box key={c.id} sx={{ py: 0.75, borderBottom: '1px solid', borderColor: 'divider' }}>
              <Typography variant="body2">
                <b>{c.consumable}</b> · {t('alerts.cartridges.installed_on', { date: formatDate(c.installed_at, i18n.language) })} ·{' '}
                {t('alerts.cartridges.removed_on', { date: formatDate(c.removed_at, i18n.language), reason: c.removal_reason ? t(`alerts.cartridges.reasons.${c.removal_reason}`) : '—' })}
                {' · '}{t('alerts.cartridges.used_total', { value: c.used_total })}
              </Typography>
            </Box>
          ))}
        </Box>
      )}
      {action && <CartridgeActionDialog action={action} onClose={(changed) => { setAction(null); if (changed) setOwnChanges((n) => n + 1); }} />}
    </Box>
  );
};

const History = ({ cartridge }: { cartridge: Cartridge }) => {
  const { t, i18n } = useTranslation();
  if (cartridge.readings.length <= 1) return null;
  return (
    <Box component="details" sx={{ mt: 0.5, '& summary': { cursor: 'pointer', typography: 'caption', color: 'primary.main' } }}>
      <summary>{t('alerts.cartridges.history')}</summary>
      <Box component="ul" sx={{ m: 0, pl: 2.5 }}>
        {cartridge.readings.map((r, i) => (
          <Typography component="li" key={i} variant="caption" sx={{ display: 'list-item' }}>
            {formatDate(r.read_at, i18n.language)} · {t('alerts.cartridges.reading_row', { kind: t(`alerts.cartridges.kinds.${r.kind}`), level: r.level })}
            {r.used > 0 && ` · ${t('alerts.cartridges.reading_used', { used: r.used })}`}{r.by && ` · ${r.by}`}{r.note && ` · ${r.note}`}
          </Typography>
        ))}
      </Box>
    </Box>
  );
};

const CartridgeActionDialog = ({ action, onClose }: { action: Action; onClose: (changed?: boolean) => void }) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { kind, cartridge } = action;
  const [level, setLevel] = useState(kind === 'refill' ? '100' : '');
  const [reason, setReason] = useState<MotivoRetiro>('AGOTADO');
  const [note, setNote] = useState('');
  const [saving, setSaving] = useState(false);
  const n = Number(level);
  const valid = kind === 'remove' || (level !== '' && Number.isInteger(n) && n >= 0 && n <= 100
    && (kind === 'reading' ? n <= cartridge.level : n > cartridge.level));

  const save = async () => {
    setSaving(true);
    try {
      if (kind === 'reading') await alertService.reading(cartridge.id, n, note.trim() || undefined);
      else if (kind === 'refill') await alertService.refill(cartridge.id, n, note.trim() || undefined);
      else await alertService.remove(cartridge.id, reason, note.trim() || undefined);
      enqueueSnackbar(t('alerts.cartridges.saved'), { variant: 'success' });
      onClose(true);
    } catch (e) {
      enqueueSnackbar(getApiErrorMessage(e, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onClose={() => onClose()} maxWidth="xs" fullWidth aria-labelledby="cartridge-action-title">
      <DialogTitle id="cartridge-action-title">{t(`alerts.cartridges.${kind}_title`)} · {cartridge.consumable}</DialogTitle>
      <DialogContent>
        {kind !== 'remove' ? (
          <TextField autoFocus fullWidth margin="dense" type="number" label={t('alerts.cartridges.level_label')} value={level}
            onChange={(e) => setLevel(e.target.value)} inputProps={{ min: 0, max: 100, inputMode: 'numeric' }} error={level !== '' && !valid}
            helperText={kind === 'reading' ? `${t('alerts.cartridges.level_help')} (${cartridge.level} %)` : t('alerts.cartridges.refill_help')} />
        ) : (
          <TextField select fullWidth margin="dense" label={t('alerts.cartridges.reason')} value={reason} onChange={(e) => setReason(e.target.value as MotivoRetiro)}>
            {(['AGOTADO', 'DANADO', 'CAMBIO'] as const).map((m) => <MenuItem key={m} value={m}>{t(`alerts.cartridges.reasons.${m}`)}</MenuItem>)}
          </TextField>
        )}
        <TextField fullWidth margin="dense" label={t('alerts.cartridges.note')} value={note} onChange={(e) => setNote(e.target.value)} inputProps={{ maxLength: 255 }} />
      </DialogContent>
      <DialogActions>
        <Button onClick={() => onClose()}>{t('common.cancel')}</Button>
        <Button variant="contained" color={kind === 'remove' ? 'warning' : 'primary'} disabled={!valid || saving} onClick={() => void save()}>{t('common.save')}</Button>
      </DialogActions>
    </Dialog>
  );
};

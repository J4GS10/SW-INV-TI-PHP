import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import {
  Box, Button, CircularProgress, IconButton, MenuItem, Stack, TextField, Tooltip, Typography,
} from '@mui/material';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';

import { PageHeader, SectionCard } from '../../components/ui';
import { getApiErrorMessage } from '../../api/errors';
import { useLiveTick } from '../../hooks/useLiveRefresh';
import { useAuth } from '../../context/auth-context';
import { alertService, type ThresholdKeyInfo, type ThresholdKeyName, type ThresholdList } from './alertService';

type Target = { site?: number | null; subject?: number | null };

/**
 * Avisos y umbrales (mejora 11). TI fija los valores generales, por licencia y por tipo; el técnico solo
 * los plazos de sus sedes (la pantalla le muestra únicamente eso). Cada cambio queda en la auditoría.
 */
const AlertThresholdsPage = () => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { user } = useAuth();
  const [data, setData] = useState<ThresholdList | null>(null);

  const tick = useLiveTick({ resources: ['avisos/umbrales'] });
  useEffect(() => {
    let vivo = true;
    alertService.thresholds()
      .then((r) => { if (vivo) setData(r); })
      .catch((e) => enqueueSnackbar(getApiErrorMessage(e, t('common.error_loading')), { variant: 'error' }));
    return () => { vivo = false; };
  }, [tick, enqueueSnackbar, t]);

  const save = async (key: ThresholdKeyName, target: Target, value: number | null) => {
    try {
      setData(await alertService.saveThreshold({ key, ...target, value }));
      enqueueSnackbar(t(value === null ? 'alerts.thresholds.removed' : 'alerts.thresholds.saved'), { variant: 'success' });
    } catch (e) {
      enqueueSnackbar(getApiErrorMessage(e, t('common.error_save')), { variant: 'error' });
    }
  };

  const technician = user?.role === 'TECNICO';

  return (
    <Box>
      <PageHeader title={t('alerts.thresholds.title')} subtitle={t(technician ? 'alerts.thresholds.help_technician' : 'alerts.thresholds.help')} />
      {!data ? (
        <Box sx={{ display: 'flex', justifyContent: 'center', py: 6 }}><CircularProgress aria-label={t('common.loading')} /></Box>
      ) : (
        <Stack spacing={2}>
          {data.keys.map((k) => <KeyCard key={k.key} info={k} data={data} onSave={save} />)}
        </Stack>
      )}
    </Box>
  );
};

const KeyCard = ({ info, data, onSave }: { info: ThresholdKeyInfo; data: ThresholdList; onSave: (k: ThresholdKeyName, target: Target, v: number | null) => Promise<void> }) => {
  const { t } = useTranslation();
  const unit = t(`alerts.thresholds.units.${info.key}`);
  const values = data.values.filter((v) => v.key === info.key);
  const general = values.find((v) => v.site === null && v.subject === null)?.value ?? info.default;
  const choices: { label: string; options: Record<string, string>; target: 'site' | 'subject' } | null = info.by_site
    ? { label: t('alerts.thresholds.site'), options: data.names.sites, target: 'site' }
    : info.subject === 'license' ? { label: t('alerts.thresholds.license'), options: data.names.licenses ?? {}, target: 'subject' }
      : info.subject === 'asset_type' ? { label: t('alerts.thresholds.asset_type'), options: data.names.asset_types ?? {}, target: 'subject' } : null;
  const specific = values.filter((v) => (choices?.target === 'site' ? v.site !== null : v.subject !== null));
  const groupTitle = info.by_site ? 'alerts.thresholds.by_site' : info.subject === 'license' ? 'alerts.thresholds.by_license' : 'alerts.thresholds.by_type';

  return (
    <SectionCard title={t(`alerts.thresholds.keys.${info.key}`)}>
      <Stack spacing={2}>
        {!info.subject_only && (
          info.global_editable ? (
            <ValueEditor key={`general-${general}`} label={t('alerts.thresholds.general')} unit={unit} min={info.min} max={info.max} value={general}
              helper={t('alerts.thresholds.default', { value: info.default ?? '—' })}
              onSave={(v) => onSave(info.key, {}, v)} onRemove={values.some((v) => v.site === null && v.subject === null) ? () => onSave(info.key, {}, null) : undefined} />
          ) : (
            <Typography variant="body2" color="text.secondary">{t('alerts.thresholds.inherited', { value: `${general ?? '—'} ${unit}` })}</Typography>
          )
        )}
        {choices && (
          <Box>
            <Typography variant="subtitle2" sx={{ mb: 1 }}>{t(groupTitle)}</Typography>
            <Stack spacing={1.5}>
              {specific.length === 0 && <Typography variant="body2" color="text.secondary">{t('alerts.thresholds.none')}</Typography>}
              {specific.map((v) => {
                const id = choices.target === 'site' ? v.site : v.subject;
                return (
                  <ValueEditor key={`${id}-${v.value}`} label={choices.options[String(id)] ?? `#${id}`} unit={unit} min={info.min} max={info.max} value={v.value}
                    onSave={(nv) => onSave(info.key, { [choices.target]: id }, nv)} onRemove={() => onSave(info.key, { [choices.target]: id }, null)} />
                );
              })}
              <AddRow info={info} unit={unit} choices={choices} taken={specific.map((v) => String(choices.target === 'site' ? v.site : v.subject))}
                onAdd={(id, value) => onSave(info.key, { [choices.target]: id }, value)} />
            </Stack>
          </Box>
        )}
      </Stack>
    </SectionCard>
  );
};

const ValueEditor = ({ label, unit, min, max, value, helper, onSave, onRemove }: {
  label: string; unit: string; min: number; max: number; value: number | null; helper?: string;
  onSave: (v: number) => Promise<void>; onRemove?: () => Promise<void>;
}) => {
  const { t } = useTranslation();
  // El padre lo monta con `key` que incluye el valor guardado: al cambiar, el borrador vuelve a empezar.
  const [draft, setDraft] = useState<string>(value === null ? '' : String(value));
  const n = Number(draft);
  const valid = draft !== '' && Number.isInteger(n) && n >= min && n <= max;
  return (
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'center' }}>
      <Typography sx={{ minWidth: { sm: 220 } }}>{label}</Typography>
      <TextField size="small" type="number" value={draft} onChange={(e) => setDraft(e.target.value)} sx={{ width: { xs: '100%', sm: 160 } }}
        inputProps={{ min, max, inputMode: 'numeric', 'aria-label': `${label} (${unit})` }} error={draft !== '' && !valid}
        helperText={helper ?? `${min}–${max} ${unit}`} InputProps={{ endAdornment: <Typography variant="caption" color="text.secondary">{unit}</Typography> }} />
      <Stack direction="row" spacing={1}>
        <Button variant="outlined" size="small" disabled={!valid || n === value} onClick={() => void onSave(n)}>{t('common.save')}</Button>
        {onRemove && (
          <Tooltip title={t('alerts.thresholds.remove')}>
            <IconButton size="small" aria-label={`${t('alerts.thresholds.remove')}: ${label}`} onClick={() => void onRemove()}><DeleteOutlineIcon fontSize="small" /></IconButton>
          </Tooltip>
        )}
      </Stack>
    </Stack>
  );
};

const AddRow = ({ info, unit, choices, taken, onAdd }: {
  info: ThresholdKeyInfo; unit: string; choices: { label: string; options: Record<string, string> }; taken: string[];
  onAdd: (id: number, value: number) => Promise<void>;
}) => {
  const { t } = useTranslation();
  const [id, setId] = useState('');
  const [value, setValue] = useState('');
  const free = Object.entries(choices.options).filter(([k]) => !taken.includes(k));
  const n = Number(value);
  const valid = id !== '' && value !== '' && Number.isInteger(n) && n >= info.min && n <= info.max;
  if (free.length === 0) return null;
  return (
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1} alignItems={{ sm: 'flex-start' }}>
      <TextField select size="small" label={choices.label} value={id} onChange={(e) => setId(e.target.value)} sx={{ minWidth: { sm: 220 } }}>
        {free.map(([k, name]) => <MenuItem key={k} value={k}>{name}</MenuItem>)}
      </TextField>
      <TextField size="small" type="number" label={`${t('alerts.thresholds.value')} (${unit})`} value={value} onChange={(e) => setValue(e.target.value)}
        sx={{ width: { xs: '100%', sm: 160 } }} inputProps={{ min: info.min, max: info.max, inputMode: 'numeric' }} helperText={`${info.min}–${info.max}`} />
      <Button variant="contained" size="small" disabled={!valid} sx={{ mt: { sm: 0.5 } }}
        onClick={() => void onAdd(Number(id), n).then(() => { setId(''); setValue(''); })}>{t('alerts.thresholds.add')}</Button>
    </Stack>
  );
};

export default AlertThresholdsPage;

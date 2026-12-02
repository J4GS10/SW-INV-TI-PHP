import { useTranslation } from 'react-i18next';
import { MenuItem, Stack, TextField, Typography } from '@mui/material';

import type { TipoCartucho } from '../../types/consumables';
import { effectiveMinimum, type ThresholdValues } from './consumableThresholds';

const toNumber = (v: string): number | null => (v === '' ? null : Number(v));

/**
 * Stock objetivo, mínimo en %, tipo de cartucho y % de aviso de tinta (mejora 11). Lo usan el diálogo
 * del consumible (TI) y el de «Mínimos y avisos» (TI y el técnico de la sede).
 */
export const ConsumableThresholdFields = ({ value, onChange, fixedMinimum }: {
  value: ThresholdValues; onChange: (v: ThresholdValues) => void; fixedMinimum: number;
}) => {
  const { t } = useTranslation();
  const set = (patch: Partial<ThresholdValues>) => onChange({ ...value, ...patch });
  const percentNeedsTarget = value.CON_Minimo_Porcentaje !== null && value.CON_Stock_Objetivo === null;
  return (
    <Stack spacing={1}>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
        <TextField fullWidth margin="dense" type="number" label={t('consumables.field_target')} value={value.CON_Stock_Objetivo ?? ''}
          onChange={(e) => set({ CON_Stock_Objetivo: toNumber(e.target.value) })} inputProps={{ min: 1, inputMode: 'numeric' }}
          helperText={t('consumables.field_target_help')} error={percentNeedsTarget} />
        <TextField fullWidth margin="dense" type="number" label={t('consumables.field_min_percent')} value={value.CON_Minimo_Porcentaje ?? ''}
          onChange={(e) => set({ CON_Minimo_Porcentaje: toNumber(e.target.value) })} inputProps={{ min: 1, max: 100, inputMode: 'numeric' }}
          helperText={t('consumables.field_min_percent_help')} />
      </Stack>
      <Typography variant="caption" color="text.secondary">
        {t('consumables.min_effective', { value: effectiveMinimum(fixedMinimum, value.CON_Stock_Objetivo, value.CON_Minimo_Porcentaje) })}
      </Typography>
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
        <TextField select fullWidth margin="dense" label={t('consumables.field_cartridge_type')} value={value.CON_Tipo_Cartucho ?? ''}
          onChange={(e) => set({ CON_Tipo_Cartucho: (e.target.value || null) as TipoCartucho | null, ...(e.target.value ? {} : { CON_Aviso_Nivel: null }) })}
          helperText={t('consumables.cartridge_type_help')}>
          <MenuItem value="">{t('consumables.cartridge_none')}</MenuItem>
          <MenuItem value="DEDICADO">{t('alerts.cartridges.types.DEDICADO')}</MenuItem>
          <MenuItem value="RECARGABLE">{t('alerts.cartridges.types.RECARGABLE')}</MenuItem>
        </TextField>
        {value.CON_Tipo_Cartucho && (
          <TextField fullWidth margin="dense" type="number" label={t('consumables.field_ink_alert')} value={value.CON_Aviso_Nivel ?? ''}
            onChange={(e) => set({ CON_Aviso_Nivel: toNumber(e.target.value) })} inputProps={{ min: 1, max: 99, inputMode: 'numeric' }}
            helperText={t('consumables.field_ink_alert_help')} />
        )}
      </Stack>
    </Stack>
  );
};

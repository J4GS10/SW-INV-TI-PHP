import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { Button, DialogActions, DialogContent, DialogTitle, TextField } from '@mui/material';

import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { withRowVersion } from '../../api/rowVersion';
import type { Consumible } from '../../types/consumables';
import { consumableService } from './consumableService';
import { ConsumableThresholdFields } from './ConsumableThresholdFields';
import { EMPTY_THRESHOLDS, type ThresholdValues } from './consumableThresholds';

/** Mínimos y avisos de un consumible: TI y el técnico de su sede, sin tocar el resto de la ficha. */
export const ConsumableThresholdsDialog = ({ consumable, onClose }: { consumable: Consumible | null; onClose: (refresh?: boolean) => void }) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [minimum, setMinimum] = useState('0');
  const [values, setValues] = useState<ThresholdValues>(EMPTY_THRESHOLDS);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!consumable) return;
    setMinimum(String(consumable.CON_Stock_Minimo ?? 0));
    setValues({
      CON_Stock_Objetivo: consumable.CON_Stock_Objetivo ?? null,
      CON_Minimo_Porcentaje: consumable.CON_Minimo_Porcentaje ?? null,
      CON_Tipo_Cartucho: consumable.CON_Tipo_Cartucho ?? null,
      CON_Aviso_Nivel: consumable.CON_Aviso_Nivel ?? null,
    });
  }, [consumable]);

  if (!consumable) return null;

  const save = async () => {
    setSaving(true);
    try {
      await consumableService.umbrales(consumable.CON_Consumible, withRowVersion({ CON_Stock_Minimo: Number(minimum), ...values }, consumable));
      enqueueSnackbar(t('consumables.thresholds_saved'), { variant: 'success' });
      onClose(true);
    } catch (e) {
      enqueueSnackbar(getApiErrorMessage(e, t('common.error_save')), { variant: 'error' });
    } finally {
      setSaving(false);
    }
  };

  return (
    <Dialog open onClose={() => onClose()} maxWidth="sm" fullWidth aria-labelledby="consumable-thresholds-title">
      <DialogTitle id="consumable-thresholds-title">{t('consumables.thresholds_title', { name: consumable.CON_Nombre })}</DialogTitle>
      <DialogContent>
        <TextField fullWidth margin="dense" type="number" label={t('consumables.field_min')} value={minimum}
          onChange={(e) => setMinimum(e.target.value)} inputProps={{ min: 0, inputMode: 'numeric' }} />
        <ConsumableThresholdFields value={values} onChange={setValues} fixedMinimum={Number(minimum) || 0} />
      </DialogContent>
      <DialogActions>
        <Button onClick={() => onClose()}>{t('common.cancel')}</Button>
        <Button variant="contained" disabled={saving || minimum === '' || Number(minimum) < 0} onClick={() => void save()}>{t('common.save')}</Button>
      </DialogActions>
    </Dialog>
  );
};

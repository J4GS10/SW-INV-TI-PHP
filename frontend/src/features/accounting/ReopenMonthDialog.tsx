import { useState } from 'react';
import { Alert, Button, Dialog, DialogActions, DialogContent, DialogTitle, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';

const MIN = 10;
const MAX = 500;

interface Props {
  open: boolean;
  month: string;
  year: number;
  saving: boolean;
  onCancel: () => void;
  onConfirm: (reason: string) => void;
}

/**
 * Reabrir un mes cerrado (solo ADMIN_TI): pide el motivo, que queda en el historial del mes y en la
 * auditoría junto con la foto anterior, que no se borra.
 */
export const ReopenMonthDialog = ({ open, month, year, saving, onCancel, onConfirm }: Props) => {
  const { t } = useTranslation();
  const [reason, setReason] = useState('');
  const length = reason.trim().length;
  const valid = length >= MIN && length <= MAX;

  return (
    <Dialog open={open} onClose={saving ? undefined : onCancel} maxWidth="sm" fullWidth
      slotProps={{ transition: { onExited: () => setReason('') } }}>
      <DialogTitle>{t('month_end.reopen_title', { month, year })}</DialogTitle>
      <DialogContent>
        <Alert severity="warning" sx={{ mb: 2 }}>{t('month_end.reopen_warning')}</Alert>
        <TextField autoFocus fullWidth multiline minRows={3} required label={t('month_end.reopen_reason')}
          value={reason} onChange={(e) => setReason(e.target.value.slice(0, MAX))}
          helperText={length < MIN ? t('month_end.reopen_reason_min', { count: MIN }) : `${length}/${MAX}`}/>
      </DialogContent>
      <DialogActions>
        <Button onClick={onCancel} disabled={saving}>{t('common.cancel')}</Button>
        <Button variant="contained" color="warning" disabled={!valid || saving} onClick={() => onConfirm(reason.trim())}>
          {t('month_end.reopen')}
        </Button>
      </DialogActions>
    </Dialog>
  );
};

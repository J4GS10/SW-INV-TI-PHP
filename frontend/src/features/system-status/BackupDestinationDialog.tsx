import { useState, type FormEvent } from 'react';
import { Alert, Box, Button, DialogActions, DialogContent, DialogTitle, Grid, LinearProgress, MenuItem, TextField, Typography } from '@mui/material';
import { useSnackbar } from 'notistack';
import { useTranslation } from 'react-i18next';
import { getApiErrorMessage, getApiFieldErrors } from '../../api/errors';
import { Dialog } from '../../components/ui/Dialog';
import type { Destination, DestinationField, DestinationType } from './backupDestinationService';
import type { BackupDestination } from './useBackupDestination';

interface FieldSpec { name: DestinationField; label?: string; help?: string; optional?: boolean; wide?: boolean; initial?: string }

const FIELDS: Record<DestinationType, FieldSpec[]> = {
  sftp: [
    { name: 'host', wide: true }, { name: 'port', initial: '22' }, { name: 'path', help: 'path_help', wide: true }, { name: 'user' }, { name: 'secret' },
  ],
  smb: [
    { name: 'host', wide: true }, { name: 'port', initial: '445' }, { name: 'container', label: 'container_smb', help: 'container_smb_help' },
    { name: 'path', label: 'path_optional', optional: true }, { name: 'domain', optional: true, wide: true }, { name: 'user' }, { name: 'secret' },
  ],
  s3: [
    { name: 'endpoint', help: 'endpoint_help', wide: true }, { name: 'region', initial: 'us-east-1' }, { name: 'container', label: 'container_s3' },
    { name: 'path', label: 'path_optional', optional: true }, { name: 'user', label: 'user_s3' }, { name: 'secret', label: 'secret_s3' },
  ],
};
const TYPES = Object.keys(FIELDS) as DestinationType[];
type Values = Partial<Record<DestinationField, string>>;

const valuesOf = (type: DestinationType, current: Destination | null): Values =>
  Object.fromEntries(FIELDS[type].map(({ name, initial = '' }) => [name, current?.type === type ? String(current[name] ?? '') : initial]));

/** It stays open while the destination is tried: if something is wrong, only that has to be corrected. */
export const BackupDestinationDialog = ({ current, onTest, onClose }: {
  current: Destination | null; onTest: BackupDestination['test']; onClose: () => void;
}) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [type, setType] = useState<DestinationType>(current?.type ?? 'sftp');
  const [values, setValues] = useState<Values>(() => valuesOf(type, current));
  const [password, setPassword] = useState('');
  const [testing, setTesting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [wrong, setWrong] = useState<string[]>([]);

  const fields = FIELDS[type];
  const complete = password !== '' && fields.every((f) => f.optional || values[f.name]?.trim());

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    if (!complete || testing) return;
    setTesting(true);
    setError(null);
    setWrong([]);
    const { port, ...rest } = values;
    try {
      const outcome = await onTest({ type, ...rest, ...(port ? { port: Number(port) } : {}) }, password);
      if (outcome !== 'saved' && outcome !== 'timeout') {
        setError(t(`system_status.destination.error.${outcome}`));
        return;
      }
      enqueueSnackbar(t(`system_status.destination.${outcome}`), { variant: outcome === 'saved' ? 'success' : 'info' });
      onClose();
    } catch (failure: unknown) {
      setWrong(Object.keys(getApiFieldErrors(failure)));
      setError(getApiErrorMessage(failure, t('common.error_save')));
    } finally {
      setTesting(false);
    }
  };

  return (
    <Dialog open onClose={testing ? undefined : onClose} maxWidth="sm" fullWidth>
      <form onSubmit={(e) => { void submit(e); }} autoComplete="off">
        <DialogTitle>{t('system_status.destination.dialog_title')}</DialogTitle>
        <DialogContent>
          <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('system_status.destination.dialog_help')}</Typography>
          <Grid container spacing={2}>
            <Grid size={12}>
              <TextField select fullWidth label={t('system_status.destination.type')} value={type} disabled={testing}
                onChange={(e) => { const next = e.target.value as DestinationType; setType(next); setValues(valuesOf(next, current)); setError(null); setWrong([]); }}>
                {TYPES.map((v) => <MenuItem key={v} value={v}>{t(`system_status.destination.type_${v}`)}</MenuItem>)}
              </TextField>
            </Grid>
            {fields.map((f) => {
              const secret = f.name === 'secret';
              const help = secret && current ? 'secret_again' : f.name === 'endpoint' && values.endpoint?.startsWith('http://') ? 'http_warning' : f.help;
              return (
                <Grid key={`${type}-${f.name}`} size={{ xs: 12, sm: f.wide ? (f.name === 'path' || f.name === 'domain' ? 12 : 8) : f.name === 'port' || f.name === 'region' ? 4 : 6 }}>
                  <TextField fullWidth required={!f.optional} disabled={testing} error={wrong.includes(f.name)}
                    type={secret ? 'password' : f.name === 'port' ? 'number' : 'text'}
                    label={t(`system_status.destination.${f.label ?? f.name}`)} value={values[f.name] ?? ''}
                    helperText={help ? t(`system_status.destination.${help}`) : undefined}
                    onChange={(e) => setValues((v) => ({ ...v, [f.name]: e.target.value }))}
                    slotProps={{ htmlInput: { autoComplete: secret ? 'new-password' : 'off', autoCapitalize: 'none', spellCheck: false, ...(f.name === 'port' ? { min: 1, max: 65535 } : {}) } }}/>
                </Grid>
              );
            })}
            <Grid size={12}>
              <TextField fullWidth required type="password" autoComplete="current-password" disabled={testing} label={t('system_status.destination.own_password')}
                value={password} onChange={(e) => setPassword(e.target.value)}/>
            </Grid>
          </Grid>
          <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 2 }}>{t('system_status.destination.encrypted')}</Typography>
        </DialogContent>
        {/* Outside what scrolls: on a phone the form is longer than the screen and the answer would not be seen. */}
        {testing && (
          <Box sx={{ px: 3, pt: 1.5 }} role="status">
            <Typography variant="body2" gutterBottom>{t('system_status.destination.testing')}</Typography>
            <LinearProgress/>
          </Box>
        )}
        {error && <Alert severity="error" sx={{ mx: 3, mt: 1.5 }}>{error}</Alert>}
        <DialogActions>
          <Button onClick={onClose} disabled={testing}>{t('common.cancel')}</Button>
          <Button type="submit" variant="contained" disabled={!complete || testing}>{t('system_status.destination.test_save')}</Button>
        </DialogActions>
      </form>
    </Dialog>
  );
};

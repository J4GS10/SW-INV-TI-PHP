import { useState } from 'react';
import { Alert, Box, Button, Chip, DialogActions, DialogContent, DialogTitle, LinearProgress, Skeleton, Stack, TextField, Typography } from '@mui/material';
import CloudDoneIcon from '@mui/icons-material/CloudDone';
import { useSnackbar } from 'notistack';
import { useTranslation } from 'react-i18next';
import { getApiErrorMessage } from '../../api/errors';
import { SectionCard } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { formatRelativeDate } from '../../utils/dates';
import { BackupDestinationDialog } from './BackupDestinationDialog';
import type { CopyState, Destination } from './backupDestinationService';
import type { BackupDestination } from './useBackupDestination';

const COLOR = { ok: 'success', copying: 'info', failing: 'error', waiting: 'default' } as const;

/** How the person would recognise the place: server, share or bucket, and folder. */
const addressOf = (d: Destination): string =>
  [d.endpoint ?? (d.port && d.port !== 22 && d.port !== 445 ? `${d.host}:${d.port}` : d.host), d.container, d.path?.replace(/^\//, '')].filter(Boolean).join('/');

const CopyRow = ({ title, detail, copy }: { title: string; detail?: string; copy: CopyState | null }) => {
  const { t, i18n } = useTranslation();
  const state = copy?.state ?? 'waiting';
  return (
    <Stack direction="row" spacing={2} sx={{ justifyContent: 'space-between', alignItems: 'flex-start' }}>
      <Box sx={{ minWidth: 0 }}>
        <Typography variant="body2" fontWeight={600}>{title}</Typography>
        {detail && <Typography variant="body2" sx={{ overflowWrap: 'anywhere' }}>{detail}</Typography>}
        <Typography variant="caption" color="text.secondary" component="p">
          {copy?.last_ok ? t('system_status.destination.last_ok', { when: formatRelativeDate(new Date(copy.last_ok * 1000), i18n.language) }) : t('system_status.destination.never')}
        </Typography>
        {copy?.state === 'failing' && (
          <Typography variant="body2" color="error" sx={{ mt: 0.5 }}>{t(`system_status.destination.error.${copy.error ?? 'FAILED'}`)}</Typography>
        )}
      </Box>
      <Chip size="small" color={COLOR[state]} label={t(`system_status.destination.state_${state}`)}/>
    </Stack>
  );
};

/**
 * The second copy of the backups. The system administrator sets here a place on the network; a disk connected to the
 * server is set when installing, because mounting it requires recreating the service.
 */
export const BackupDestinationCard = ({ replica }: { replica: BackupDestination }) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [dialog, setDialog] = useState<'edit' | 'remove' | null>(null);
  const [password, setPassword] = useState('');
  const [removing, setRemoving] = useState(false);
  const { state } = replica;
  const tr = (key: string, options?: Record<string, unknown>) => t(`system_status.destination.${key}`, options ?? {});

  const closeRemove = () => { setDialog(null); setPassword(''); };
  const remove = async () => {
    setRemoving(true);
    try {
      await replica.remove(password);
      closeRemove();
      enqueueSnackbar(tr('removed'), { variant: 'success' });
    } catch (error: unknown) {
      enqueueSnackbar(getApiErrorMessage(error, t('common.error_save')), { variant: 'error' });
    } finally {
      setRemoving(false);
    }
  };

  if (state === null) {
    return <SectionCard icon={<CloudDoneIcon/>} title={tr('title')} subtitle={tr('help')}><Skeleton height={80}/></SectionCard>;
  }
  const { network, request } = state;
  return (
    <SectionCard icon={<CloudDoneIcon/>} title={tr('title')} subtitle={tr('help')}>
      <Stack spacing={2}>
        {!state.alive && <Alert severity="warning">{tr('unavailable')}</Alert>}
        {state.alive && !state.folder && !state.remote && !network && <Alert severity="warning">{tr('none')}</Alert>}
        {state.folder && <CopyRow title={tr('folder')} copy={state.folder}/>}
        {state.remote && <CopyRow title={tr('remote')} copy={state.remote}/>}
        {network && (
          <Box>
            <CopyRow title={`${tr('network')} · ${tr(`type_${network.destination.type}`)}`} detail={addressOf(network.destination)} copy={network.copy}/>
            {network.fingerprints.map((f) => (
              <Typography key={f} variant="caption" color="text.secondary" component="p" sx={{ overflowWrap: 'anywhere' }}>{tr('fingerprint', { value: f })}</Typography>
            ))}
          </Box>
        )}
        {request?.pending && dialog !== 'edit' && (
          <Box role="status">
            <Typography variant="body2" gutterBottom>{tr('testing')}</Typography>
            <LinearProgress/>
          </Box>
        )}
        {request?.error && dialog !== 'edit' && <Alert severity="error">{tr('last_failed', { reason: tr(`error.${request.error}`) })}</Alert>}
        <Stack direction="row" spacing={1}>
          <Button variant={network ? 'outlined' : 'contained'} disabled={!state.alive || request?.pending} onClick={() => setDialog('edit')}>{tr(network ? 'change' : 'configure')}</Button>
          {network && <Button color="error" onClick={() => setDialog('remove')}>{tr('remove')}</Button>}
        </Stack>
      </Stack>

      {dialog === 'edit' && <BackupDestinationDialog current={network?.destination ?? null} onTest={replica.test} onClose={() => setDialog(null)}/>}
      <Dialog open={dialog === 'remove'} onClose={closeRemove} maxWidth="xs" fullWidth>
        <DialogTitle>{tr('remove_title')}</DialogTitle>
        <DialogContent>
          <Typography variant="body2" sx={{ mb: 2 }}>{tr('remove_text')}</Typography>
          <TextField autoFocus fullWidth type="password" autoComplete="current-password" label={tr('own_password')} value={password}
            onChange={(e) => setPassword(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter' && password) void remove(); }}/>
        </DialogContent>
        <DialogActions>
          <Button onClick={closeRemove} disabled={removing}>{t('common.cancel')}</Button>
          <Button color="error" variant="contained" disabled={removing || !password} onClick={() => { void remove(); }}>{tr('remove')}</Button>
        </DialogActions>
      </Dialog>
    </SectionCard>
  );
};

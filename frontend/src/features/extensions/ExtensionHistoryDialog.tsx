import { useEffect, useState } from 'react';
import { Alert, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, Stack, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { Dialog } from '../../components/ui/Dialog';
import { getApiErrorMessage } from '../../api/errors';
import { formatDateTimeValue } from '../../utils/dates';
import { extensionService, type Extension, type ExtensionEvent } from './extensionService';

/** What happened to an extension: who had it, on which phone and who changed it. Mount it only while open. */
export const ExtensionHistoryDialog = ({ extension, onClose }: { extension: Extension; onClose: () => void }) => {
  const { t } = useTranslation();
  const [events, setEvents] = useState<ExtensionEvent[] | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    let alive = true;
    extensionService.history(extension.id).then((list) => { if (alive) setEvents(list); })
      .catch((err: unknown) => { if (alive) setError(getApiErrorMessage(err, t('common.error_loading'))); });
    return () => { alive = false; };
  }, [extension.id, t]);

  return (
    <Dialog open onClose={onClose} maxWidth="sm" fullWidth>
      <DialogTitle>{t('extensions.history_title', { number: extension.number })}</DialogTitle>
      <DialogContent dividers>
        {error && <Alert severity="error">{error}</Alert>}
        {!events && !error && <CircularProgress size={24}/>}
        <Stack spacing={1.5}>
          {events?.map((e) => (
            <div key={e.id}>
              <Typography variant="body2" fontWeight={600}>{t(`extensions.events.${e.type}`)}</Typography>
              <Typography variant="body2">{[e.number, e.position, e.area, e.asset_code].filter(Boolean).join(' · ')}</Typography>
              <Typography variant="caption" color="text.secondary">{[formatDateTimeValue(e.at), e.user].filter(Boolean).join(' · ')}</Typography>
            </div>
          ))}
        </Stack>
      </DialogContent>
      <DialogActions><Button onClick={onClose}>{t('common.close')}</Button></DialogActions>
    </Dialog>
  );
};

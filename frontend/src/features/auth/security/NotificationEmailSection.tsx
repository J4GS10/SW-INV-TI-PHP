import { useCallback, useEffect, useState } from 'react';
import { Alert, Box, Button, Collapse, ListItem, ListItemIcon, ListItemText, Stack, TextField } from '@mui/material';
import MailOutlineIcon from '@mui/icons-material/MailOutline';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { getApiErrorMessage } from '../../../api/errors';
import { useAuth } from '../../../context/auth-context';
import { EMAIL_PATTERN } from '../../../utils/email';
import { authService } from '../authService';

/**
 * Where the administrator of the system receives the messages of their own account: nobody else can change it for them.
 * It may be the mailbox of their personal account.
 */
export const NotificationEmailSection = () => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { user } = useAuth();
  const allowed = user?.role === 'SUPER_ADMIN';
  const [current, setCurrent] = useState<string | null>(null);
  const [editing, setEditing] = useState(false);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const load = useCallback(() => {
    if (allowed) authService.notificationEmail().then(setCurrent).catch(() => setCurrent(null));
  }, [allowed]);
  useEffect(() => { load(); }, [load]);

  if (!allowed) return null;

  const open = () => { setEditing(true); setEmail(''); setPassword(''); setError(''); };
  const ready = EMAIL_PATTERN.test(email.trim()) && password !== '';
  const save = async () => {
    setSaving(true);
    setError('');
    try {
      await authService.setNotificationEmail(email.trim(), password);
      enqueueSnackbar(t('notification_email.saved'), { variant: 'success' });
      setEditing(false);
      load();
    } catch (err) {
      setError(getApiErrorMessage(err, t('common.error_save')));
    } finally {
      setSaving(false);
    }
  };

  return (<>
    <ListItem disableGutters sx={{ gap: 2, py: 1.25, alignItems: 'center' }}>
      <ListItemIcon sx={{ minWidth: 0, color: 'text.secondary' }}><MailOutlineIcon/></ListItemIcon>
      <ListItemText sx={{ my: 0, minWidth: 0, overflowWrap: 'anywhere' }} primary={t('notification_email.title')} secondary={current ?? t('notification_email.none')}
        primaryTypographyProps={{ variant: 'body2', fontWeight: 700, component: 'div' }} secondaryTypographyProps={{ variant: 'caption' }}/>
      {!editing && <Button size="small" variant="outlined" onClick={open} sx={{ flexShrink: 0 }}>{t('notification_email.change')}</Button>}
    </ListItem>
    <Box component="li" sx={{ listStyle: 'none' }}>
      <Collapse in={editing} unmountOnExit>
        <Stack spacing={2} sx={{ pl: { xs: 0, sm: 7 }, pb: 2, pt: 1 }}>
          <TextField autoFocus type="email" label={t('notification_email.new')} value={email} onChange={(e) => setEmail(e.target.value)} helperText={t('notification_email.help')}
            slotProps={{ htmlInput: { maxLength: 150 } }}/>
          <TextField type="password" autoComplete="current-password" label={t('auth.current_password')} value={password} onChange={(e) => setPassword(e.target.value)}/>
          {error && <Alert severity="error">{error}</Alert>}
          <Stack direction="row" spacing={1} justifyContent="flex-end">
            <Button color="inherit" onClick={() => setEditing(false)} disabled={saving}>{t('common.cancel')}</Button>
            <Button variant="contained" onClick={() => void save()} disabled={!ready || saving}>{t('common.save')}</Button>
          </Stack>
        </Stack>
      </Collapse>
    </Box>
  </>);
};

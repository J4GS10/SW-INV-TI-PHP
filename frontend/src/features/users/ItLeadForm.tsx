import { useState } from 'react';
import { Box, Button, CircularProgress, Stack, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { getApiErrorMessage } from '../../api/errors';
import { setupService } from '../../api/setupService';
import { SectionCard } from '../../components/ui';

interface Props {
  /** The account exists: its temporary password is shown only once. */
  onAppointed: (password: string, name: string) => void;
}

const usernameFrom = (email: string) => email.split('@')[0].toLowerCase().replace(/[^a-z0-9._-]/g, '').slice(0, 50);

/**
 * The one task of a new installation for the system administrator: who is in charge of IT. Only name, e-mail and
 * username; the server adds the department, the position and access to every site.
 */
export const ItLeadForm = ({ onAppointed }: Props) => {
  const { t, i18n } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [firstName, setFirstName] = useState('');
  const [lastName, setLastName] = useState('');
  const [email, setEmail] = useState('');
  /** Null while it follows the e-mail. */
  const [typedUsername, setTypedUsername] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);
  const username = typedUsername ?? usernameFrom(email);
  const valid = firstName.trim().length >= 2 && lastName.trim().length >= 2 && /^\S+@\S+\.\S+$/.test(email.trim()) && username.trim().length >= 4;

  const save = async () => {
    setSaving(true);
    try {
      const done = await setupService.appointItLead({ first_name: firstName.trim(), last_name: lastName.trim(), email: email.trim(),
        username: username.trim(), language: (i18n.resolvedLanguage ?? 'es').slice(0, 2) });
      onAppointed(done.temporary_password, `${firstName.trim()} ${lastName.trim()} (${done.username})`);
    } catch (err: unknown) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
      setSaving(false);
    }
  };

  return (
    <Box sx={{ maxWidth: 640 }}>
      <SectionCard title={t('setup.lead.title')}>
        <form onSubmit={(e) => { e.preventDefault(); if (valid && !saving) void save(); }}>
          <Stack spacing={2}>
            <Typography variant="body2" color="text.secondary">{t('setup.lead.intro')}</Typography>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
              <TextField autoFocus required fullWidth label={t('setup.lead.first_name')} value={firstName} onChange={(e) => setFirstName(e.target.value)} slotProps={{ htmlInput: { maxLength: 50 } }}/>
              <TextField required fullWidth label={t('setup.lead.last_name')} value={lastName} onChange={(e) => setLastName(e.target.value)} slotProps={{ htmlInput: { maxLength: 50 } }}/>
            </Stack>
            <TextField required fullWidth type="email" label={t('setup.lead.email')} value={email} onChange={(e) => setEmail(e.target.value)} helperText={t('setup.lead.email_help')}
              slotProps={{ htmlInput: { maxLength: 150 } }}/>
            <TextField required fullWidth label={t('setup.lead.username')} value={username} onChange={(e) => setTypedUsername(e.target.value)} helperText={t('setup.lead.username_help')}
              slotProps={{ htmlInput: { maxLength: 50, autoComplete: 'off' } }}/>
            <Box display="flex" justifyContent="flex-end">
              <Button type="submit" variant="contained" disabled={!valid || saving}>{saving ? <CircularProgress size={20}/> : t('setup.lead.save')}</Button>
            </Box>
          </Stack>
        </form>
      </SectionCard>
    </Box>
  );
};

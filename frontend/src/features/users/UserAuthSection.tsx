import { Controller, type Control, type FieldErrors } from 'react-hook-form';
import { Button, FormControlLabel, IconButton, InputAdornment, MenuItem, Radio, RadioGroup, Stack, Switch, TextField, Tooltip, Typography } from '@mui/material';
import AutorenewIcon from '@mui/icons-material/Autorenew';
import ContentCopyIcon from '@mui/icons-material/ContentCopy';
import { Visibility, VisibilityOff } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { SectionCard } from '../../components/ui';
import { meetsPolicy, type PasswordPolicy } from '../../utils/password';
import { PasswordChecklist } from '../auth/security/PasswordChecklist';
import type { AuthMethod, UserFormValues } from './userForm';

interface Props {
  control: Control<UserFormValues>;
  errors: FieldErrors<UserFormValues>;
  isEdit: boolean;
  /** Single sign-on identifies an employee: an account without one only uses its password. */
  ssoAvailable?: boolean;
  authMethod: AuthMethod;
  ssoEnabled: boolean;
  password: string;
  username: string;
  policy: PasswordPolicy;
  showPassword: boolean;
  onToggleShowPassword: () => void;
  /** New temporary password that meets the policy, shown at once. */
  onGenerate: () => void;
}

/**
 * How the person signs in. Creating: a temporary password (generated, shown and copied) or single sign-on.
 * Editing: single sign-on on or off; the password is changed through a reset, never typed here.
 */
export const UserAuthSection = ({ control, errors, isEdit, ssoAvailable = true, authMethod, ssoEnabled, password, username, policy, showPassword, onToggleShowPassword, onGenerate }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();

  const copyPassword = () => {
    if (!password) return;
    navigator.clipboard?.writeText(password).then(
      () => enqueueSnackbar(t('users.temp_password.copied'), { variant: 'success' }),
      () => undefined,
    );
  };

  const providerSelect = (
    <Controller
      name="USU_SSO_Provider"
      control={control}
      render={({ field }) => (
        <TextField {...field} select fullWidth margin="dense" label={t('users.dialog.sso_provider')} helperText={t('users.dialog.sso_provider_hint')}>
          <MenuItem value="">{t('users.dialog.sso_any')}</MenuItem>
          <MenuItem value="microsoft">Microsoft 365</MenuItem>
          <MenuItem value="google">Google Workspace</MenuItem>
        </TextField>
      )}
    />
  );

  if (isEdit && !ssoAvailable) {
    return (
      <SectionCard title={t('users.sections.authentication')}>
        <Typography variant="caption" color="text.secondary">{t('users.dialog.password_via_reset')}</Typography>
      </SectionCard>
    );
  }

  if (isEdit) {
    return (
      <SectionCard title={t('users.sections.authentication')}>
        <Controller
          name="USU_SSO_Habilitado"
          control={control}
          render={({ field }) => (
            <FormControlLabel control={<Switch checked={field.value} onChange={(_, checked) => field.onChange(checked)} />} label={t('users.dialog.sso_enabled')} />
          )}
        />
        {ssoEnabled && providerSelect}
        <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 1 }}>{t('users.dialog.password_via_reset')}</Typography>
      </SectionCard>
    );
  }

  return (
    <SectionCard title={t('users.sections.authentication')}>
      {ssoAvailable && <Controller
        name="authMethod"
        control={control}
        render={({ field }) => (
          <RadioGroup {...field} row sx={{ columnGap: 2 }}>
            <FormControlLabel value="password" control={<Radio />} label={t('users.dialog.method_password')} />
            <FormControlLabel value="sso" control={<Radio />} label={t('users.dialog.method_sso')} />
          </RadioGroup>
        )}
      />}
      {authMethod === 'password' ? (
        <Stack spacing={1.25} sx={{ mt: 1 }}>
          <Stack direction="row" spacing={1} alignItems="flex-start">
            <Controller
              name="USU_Password"
              control={control}
              rules={{ validate: (value) => authMethod !== 'password' || meetsPolicy(value, policy, username) }}
              render={({ field }) => (
                <TextField
                  {...field}
                  fullWidth
                  required
                  type={showPassword ? 'text' : 'password'}
                  label={t('users.dialog.temporary_password')}
                  autoComplete="new-password"
                  error={!!errors.USU_Password}
                  InputProps={{
                    sx: showPassword ? { fontFamily: 'monospace' } : undefined,
                    endAdornment: (
                      <InputAdornment position="end">
                        {password && (
                          <Tooltip title={t('users.temp_password.copy')}>
                            <IconButton size="small" onClick={copyPassword} aria-label={t('users.temp_password.copy')}>
                              <ContentCopyIcon fontSize="small" />
                            </IconButton>
                          </Tooltip>
                        )}
                        <IconButton size="small" edge="end" onClick={onToggleShowPassword} aria-label={t('auth.toggle_password_visibility')}>
                          {showPassword ? <VisibilityOff fontSize="small" /> : <Visibility fontSize="small" />}
                        </IconButton>
                      </InputAdornment>
                    ),
                  }}
                />
              )}
            />
            <Button variant="outlined" startIcon={<AutorenewIcon />} onClick={onGenerate} sx={{ flexShrink: 0, height: 56 }}>
              {t('users.dialog.generate')}
            </Button>
          </Stack>
          <Typography variant="caption" color="text.secondary">{t('users.dialog.temporary_password_hint')}</Typography>
          <PasswordChecklist password={password} policy={policy} username={username} />
        </Stack>
      ) : providerSelect}
    </SectionCard>
  );
};

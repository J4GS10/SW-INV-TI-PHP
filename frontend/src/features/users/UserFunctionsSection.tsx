import { Controller, type Control } from 'react-hook-form';
import { Alert, Checkbox, FormControlLabel, Stack, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { SectionCard } from '../../components/ui';
import type { UserRole } from '../../types/auth';
import { functionsForRole } from '../../utils/roles';
import type { UserFormValues } from './userForm';

interface Props {
  control: Control<UserFormValues>;
  role: UserRole | '';
}

/** What this account may do on top of its role. Only the functions its role may receive are offered. */
export const UserFunctionsSection = ({ control, role }: Props) => {
  const { t } = useTranslation();
  const available = functionsForRole(role);
  if (available.length === 0) return null;
  return (
    <SectionCard title={t('users.functions.title')} subtitle={t('users.functions.subtitle')}>
      <Controller name="functions" control={control} render={({ field }) => (
        <Stack spacing={0.5}>
          {available.map((f) => (
            <FormControlLabel key={f} sx={{ alignItems: 'flex-start', mr: 0 }}
              control={<Checkbox size="small" sx={{ pt: 0.25 }} checked={field.value.includes(f)}
                onChange={(_, checked) => field.onChange(checked ? [...field.value, f] : field.value.filter((x) => x !== f))}/>}
              label={<>
                <Typography variant="body2" component="span" sx={{ fontWeight: 600, display: 'block' }}>{t(`users.functions.${f}.name`)}</Typography>
                <Typography variant="caption" component="span" color="text.secondary" sx={{ display: 'block' }}>{t(`users.functions.${f}.help`)}</Typography>
              </>}/>
          ))}
          {role === 'COMPRAS' && field.value.includes('APPROVE_REQUESTS') && <Alert severity="warning">{t('users.functions.purchasing_approves')}</Alert>}
        </Stack>
      )}/>
    </SectionCard>
  );
};

import { Controller, type Control, type FieldErrors } from 'react-hook-form';
import { Alert, Autocomplete, FormControlLabel, Stack, Switch, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import type { SedeAlcance } from '../../api/scopeService';
import { SectionCard, SuggestionHint } from '../../components/ui';
import type { SuggestionHintState } from '../../hooks/useSuggestion';
import type { UserFormValues } from './userForm';

interface Props {
  control: Control<UserFormValues>;
  errors: FieldErrors<UserFormValues>;
  isSuperAdmin: boolean;
  /** Governance roles see every site by definition. */
  roleIsAlwaysGlobal: boolean;
  isItAdmin: boolean;
  scopeGlobal: boolean;
  sedes: SedeAlcance[];
  loadingSedes: boolean;
  hint: SuggestionHintState | null;
}

/** Which sites the account sees: all of them (granted only by a SUPER_ADMIN) or the ones listed. */
export const UserScopeSection = ({ control, errors, isSuperAdmin, isItAdmin, roleIsAlwaysGlobal, scopeGlobal, sedes, loadingSedes, hint }: Props) => {
  const { t } = useTranslation();
  return (
    <SectionCard title={t('scope.title')}>
      {roleIsAlwaysGlobal ? (
        <Typography variant="body2" color="text.secondary">{t('scope.role_always_global')}</Typography>
      ) : (
        <Stack spacing={1}>
          {(isSuperAdmin || scopeGlobal) && (
            <Controller
              name="USU_Alcance_Global"
              control={control}
              render={({ field }) => (
                <FormControlLabel
                  control={(
                    // Only a SUPER_ADMIN grants it; removing it is allowed.
                    <Switch checked={field.value} disabled={!isSuperAdmin && !field.value} onChange={(_, checked) => field.onChange(checked)} />
                  )}
                  label={t('scope.global')}
                />
              )}
            />
          )}
          {isSuperAdmin && <Typography variant="caption" color="text.secondary">{t('scope.global_help')}</Typography>}
          {!scopeGlobal && isItAdmin && <Alert severity="info">{t('scope.it_admin_by_site')}</Alert>}
          {!scopeGlobal && (
            <>
              <Controller
                name="sedes"
                control={control}
                rules={{ validate: (value) => scopeGlobal || roleIsAlwaysGlobal || value.length > 0 }}
                render={({ field }) => (
                  <Autocomplete
                    multiple
                    options={sedes}
                    loading={loadingSedes}
                    value={sedes.filter((s) => field.value.includes(s.SED_Sede))}
                    onChange={(_, selected) => field.onChange(selected.map((s) => s.SED_Sede))}
                    getOptionLabel={(s) => (s.ubicacion ? `${s.SED_Nombre} · ${s.ubicacion}` : s.SED_Nombre)}
                    isOptionEqualToValue={(option, selected) => option.SED_Sede === selected.SED_Sede}
                    filterSelectedOptions
                    renderInput={(params) => (
                      <TextField {...params} margin="dense" required label={t('scope.sedes')} error={!!errors.sedes}
                        helperText={errors.sedes ? t('scope.sedes_required') : t('scope.sedes_help')} />
                    )}
                  />
                )}
              />
              <SuggestionHint hint={hint} />
            </>
          )}
        </Stack>
      )}
    </SectionCard>
  );
};

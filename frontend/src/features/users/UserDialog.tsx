import { useEffect, useMemo, useRef, useState } from 'react';
import { Controller, useForm } from 'react-hook-form';
import { Autocomplete, Box, Button, Checkbox, CircularProgress, DialogActions, DialogContent, DialogTitle, FormControlLabel, MenuItem, Stack, TextField, Typography } from '@mui/material';
import ErrorOutlineIcon from '@mui/icons-material/ErrorOutline';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { useLastItAdminConfirmation } from './useLastItAdminConfirmation';
import { userService } from './userService';
import { PersonaResumen, PoliticaSeguridad, UsuarioSistema, UsuarioUpdatePayload } from '../../types/users';
import { useAuth } from '../../context/auth-context';
import { UserRole } from '../../types/auth';
import { getApiErrorMessage } from '../../api/errors';
import { createSearchFilter } from '../../utils/autocomplete';
import { DEFAULT_PASSWORD_POLICY, generateStrongPassword, policyFromSummary } from '../../utils/password';
import { ALWAYS_GLOBAL_ROLES, functionsForRole, grantableRoles } from '../../utils/roles';
import { EMAIL_PATTERN } from '../../utils/email';
import { useSedes } from '../../hooks/useSedes';
import { ContextCaption, SectionCard, SuggestionHint } from '../../components/ui';
import { useEntityContext } from '../../hooks/useEntityContext';
import { useSuggestion } from '../../hooks/useSuggestion';
import { suggestionService } from '../../api/suggestionService';
import { personContextLine, roleReason } from '../../utils/suggestionReasons';
import { Dialog } from '../../components/ui/Dialog';
import { withRowVersion } from '../../api/rowVersion';
import { useInlinePersonCreate } from '../persons/useInlinePersonCreate';
import { InlineCreateButton } from '../../components/ui/InlineCreateButton';
import { emptyUserForm, type UserFormValues } from './userForm';
import { UserScopeSection } from './UserScopeSection';
import { UserFunctionsSection } from './UserFunctionsSection';
import { UserAuthSection } from './UserAuthSection';
import { useNobodyFoundText } from '../../hooks/useEmptyListText';

interface Props {
  open: boolean;
  onClose: (refresh?: boolean) => void;
  userToEdit?: UsuarioSistema | null;
  /** Política vigente (resumen de seguridad), para validar la contraseña y avisar del MFA obligatorio. */
  policy?: PoliticaSeguridad | null;
  /** Alta: persona ya elegida (asistente de ingreso de empleado). */
  personaInicial?: string;
}


const personFilter = createSearchFilter<PersonaResumen>((person) => [
  person.PER_Primer_Nombre,
  person.PER_Segundo_Nombre ?? '',
  person.PER_Primer_Apellido,
  person.PER_Segundo_Apellido ?? '',
  person.PER_Email_Corporativo,
].join(' '));

const personLabel = (person: PersonaResumen) => [
  person.PER_Primer_Nombre,
  person.PER_Segundo_Nombre,
  person.PER_Primer_Apellido,
  person.PER_Segundo_Apellido,
].filter(Boolean).join(' ');

export const UserDialog = ({ open, onClose, userToEdit, policy, personaInicial }: Props) => {
  const { t } = useTranslation();
  const nobodyFound = useNobodyFoundText();
  const { enqueueSnackbar } = useSnackbar();
  const { user: currentUser } = useAuth();
  const isEdit = !!userToEdit;
  const withLastItAdminConfirmed = useLastItAdminConfirmation();
  const isSuperAdmin = currentUser?.role === 'SUPER_ADMIN';
  const passwordPolicy = useMemo(() => (policy ? policyFromSummary(policy) : DEFAULT_PASSWORD_POLICY), [policy]);
  // El formulario se prepara al abrir con la política vigente; una recarga en vivo de la política no lo reinicia.
  const politicaVigente = useRef(passwordPolicy);
  useEffect(() => { politicaVigente.current = passwordPolicy; }, [passwordPolicy]);

  const { control, handleSubmit, reset, watch, setValue, formState: { errors } } = useForm<UserFormValues>({ mode: 'onChange',
    defaultValues: emptyUserForm,
  });
  const authMethod = watch('authMethod');
  const ssoEnabled = watch('USU_SSO_Habilitado');
  const password = watch('USU_Password');
  const role = watch('USU_Rol');
  const personId = watch('PER_Persona');
  const username = watch('USU_Username');
  const withoutEmployee = watch('withoutEmployee');
  // Sin empleado solo se administra el sistema: los demás roles dependen de la sede y del área de alguien.
  const roleOptions = grantableRoles(currentUser?.role).filter((r) => !withoutEmployee || ALWAYS_GLOBAL_ROLES.includes(r));
  const toggleWithoutEmployee = (value: boolean) => {
    setValue('withoutEmployee', value);
    setValue('PER_Persona', '');
    if (value) {
      setValue('USU_Rol', 'SUPER_ADMIN');
      setValue('authMethod', 'password');
    }
  };
  // Contexto de la persona elegida (solo al crear): usuario, rol y organización sugeridos.
  const personCtx = useEntityContext(isEdit ? null : personId, suggestionService.persona);
  const ctx = personCtx.data;
  const existingUser = ctx?.usuario ?? null;
  const pending = personCtx.loading ? undefined : null;
  const usernameHint = useSuggestion<string>({
    current: username,
    empty: '',
    enabled: open && !isEdit,
    apply: (value) => setValue('USU_Username', value, { shouldDirty: true, shouldValidate: value !== '' }),
    suggestion: ctx?.username_sugerido
      ? { value: ctx.username_sugerido, label: ctx.username_sugerido, reason: t('suggestions.reasons.username_email') }
      : pending,
  });
  const suggestedRole = ctx?.rol_sugerido && roleOptions.includes(ctx.rol_sugerido.rol) ? ctx.rol_sugerido : null;
  const roleHint = useSuggestion<UserRole | ''>({
    current: role,
    empty: '',
    enabled: open && !isEdit,
    apply: (value) => setValue('USU_Rol', value, { shouldDirty: true, shouldValidate: value !== '' }),
    suggestion: suggestedRole
      ? { value: suggestedRole.rol, label: t(`users.roles.${suggestedRole.rol}`), reason: roleReason(t, suggestedRole.origen) }
      : pending,
  });
  const personLine = ctx ? personContextLine(t, ctx, false) : '';
  // Alcance de datos. Los roles de gobierno ven todas las sedes por definición.
  const scopeGlobal = watch('USU_Alcance_Global');
  const scopeSedes = watch('sedes');
  const roleIsAlwaysGlobal = role !== '' && ALWAYS_GLOBAL_ROLES.includes(role);
  const { sedes: sedeOptions, loading: loadingSedes } = useSedes(open);
  const alcanceSug = ctx?.alcance_sugerido;
  // Sugerencia de mínimo privilegio: la sede de la persona (nunca el alcance global).
  const scopeHint = useSuggestion<string>({
    current: scopeSedes.join(','),
    empty: '',
    enabled: open && !isEdit && !scopeGlobal && !roleIsAlwaysGlobal,
    apply: (value) => setValue('sedes', value ? value.split(',').map(Number) : [], { shouldDirty: true, shouldValidate: true }),
    suggestion: alcanceSug && alcanceSug.sedes.every((id) => sedeOptions.some((s) => s.SED_Sede === id))
      ? {
          value: alcanceSug.sedes.join(','),
          label: sedeOptions.filter((s) => alcanceSug.sedes.includes(s.SED_Sede)).map((s) => s.SED_Nombre).join(', '),
          reason: t('scope.reasons.person_sede'),
        }
      : personCtx.loading || loadingSedes ? undefined : null,
  });
  const [personas, setPersonas] = useState<PersonaResumen[]>([]);
  // El empleado aún no está registrado: se crea aquí mismo y queda elegido (mejora 15).
  const [personText, setPersonText] = useState('');
  const personCreate = useInlinePersonCreate((nueva) => {
    setPersonas((all) => (all.some((p) => p.PER_Persona === nueva.PER_Persona) ? all : [...all, nueva]));
    setValue('PER_Persona', nueva.PER_Persona, { shouldDirty: true, shouldValidate: true });
  });
  const [loading, setLoading] = useState(false);
  const [showPassword, setShowPassword] = useState(false);

  useEffect(() => {
    if (!open) return;
    setShowPassword(false);
    if (isEdit && userToEdit) {
      // En edición la persona es fija (única opción, no editable).
      if (userToEdit.persona) setPersonas([userToEdit.persona]);
      reset({
        PER_Persona: userToEdit.persona?.PER_Persona ?? '',
        USU_Username: userToEdit.USU_Username,
        PER_Email_Corporativo: userToEdit.persona?.PER_Email_Corporativo ?? '',
        withoutEmployee: !!userToEdit.without_employee,
        accountName: '',
        notificationEmail: userToEdit.notification_email ?? '',
        USU_Password: '',
        USU_Rol: userToEdit.USU_Rol,
        authMethod: userToEdit.USU_SSO_Habilitado ? 'sso' : 'password',
        USU_SSO_Habilitado: userToEdit.USU_SSO_Habilitado,
        USU_SSO_Provider: userToEdit.USU_SSO_Provider ?? '',
        USU_Alcance_Global: !!userToEdit.USU_Alcance_Global,
        sedes: (userToEdit.sedes ?? []).map((s) => s.SED_Sede),
        functions: userToEdit.functions ?? [],
      });
    } else {
      userService.getPersonasSinUsuario()
        .then(setPersonas)
        .catch(() => enqueueSnackbar(t('common.error_loading'), { variant: 'error' }));
      // La clave temporal ya viene generada: se ve y se copia sin pedirla.
      reset({ ...emptyUserForm, PER_Persona: personaInicial ?? '', USU_Password: generateStrongPassword(16, politicaVigente.current) });
      setShowPassword(true);
    }
  }, [open, userToEdit, isEdit, reset, enqueueSnackbar, t, personaInicial]);

  const generate = () => {
    setValue('USU_Password', generateStrongPassword(16, passwordPolicy), { shouldValidate: true });
    setShowPassword(true);
  };


  const scopePayload = (data: UserFormValues) => {
    if (ALWAYS_GLOBAL_ROLES.includes(data.USU_Rol as UserRole)) return {};
    return data.USU_Alcance_Global
      ? { USU_Alcance_Global: true, sedes: [] }
      : { USU_Alcance_Global: false, sedes: data.sedes };
  };

  const onSubmit = async (data: UserFormValues) => {
    setLoading(true);
    try {
      if (isEdit && userToEdit) {
        const payload: UsuarioUpdatePayload = {
          USU_Rol: data.USU_Rol as UserRole,
          USU_SSO_Habilitado: data.USU_SSO_Habilitado,
          USU_SSO_Provider: data.USU_SSO_Habilitado ? data.USU_SSO_Provider || null : null,
          ...scopePayload(data),
          functions: functionsForRole(data.USU_Rol).filter((f) => data.functions.includes(f)),
          notification_email: data.notificationEmail.trim() || null,
          ...(!data.withoutEmployee && data.PER_Email_Corporativo.trim() ? { PER_Email_Corporativo: data.PER_Email_Corporativo.trim() } : {}),
        };
        await withLastItAdminConfirmed((confirmed) => userService.updateUser(userToEdit.USU_Usuario, withRowVersion(payload, userToEdit), confirmed));
        enqueueSnackbar(t('users.messages.updated'), { variant: 'success' });
      } else {
        const sso = data.authMethod === 'sso';
        await userService.createUser({
          ...(data.withoutEmployee
            ? { without_employee: true, account_name: data.accountName.trim() }
            : { PER_Persona: data.PER_Persona }),
          notification_email: data.notificationEmail.trim() || null,
          USU_Username: data.USU_Username.trim(),
          USU_Rol: data.USU_Rol as UserRole,
          USU_Password: sso ? undefined : data.USU_Password,
          USU_SSO_Habilitado: sso,
          USU_SSO_Provider: sso ? data.USU_SSO_Provider || null : null,
          ...scopePayload(data),
          functions: functionsForRole(data.USU_Rol).filter((f) => data.functions.includes(f)),
        });
        enqueueSnackbar(t('users.messages.created_success'), { variant: 'success' });
      }
      onClose(true);
    } catch (error) {
      enqueueSnackbar(getApiErrorMessage(error, t('common.error_generic')), { variant: 'error' });
    } finally {
      setLoading(false);
    }
  };


  const roleRequiresMfa = Boolean(policy?.mfa_roles_obligatorios.includes(role));
  const usesSso = isEdit ? ssoEnabled : authMethod === 'sso';

  return (
    <Dialog open={open} onClose={() => onClose()} maxWidth="sm" fullWidth>
      <DialogTitle>{isEdit ? t('users.dialog.edit_title') : t('users.dialog.title')}</DialogTitle>

      <form onSubmit={handleSubmit(onSubmit)} noValidate>
        <DialogContent>
          <Stack spacing={2} sx={{ mt: 1 }}>
            <SectionCard title={t('users.sections.account')}>
              {!isEdit && isSuperAdmin && !personaInicial && (
                <FormControlLabel control={<Checkbox checked={withoutEmployee} onChange={(_, checked) => toggleWithoutEmployee(checked)}/>}
                  label={t('users.dialog.without_employee')}/>
              )}
              {!isEdit && withoutEmployee && (
                <Controller name="accountName" control={control} rules={{ validate: (v) => !withoutEmployee || v.trim().length >= 2 }} render={({ field }) => (
                  <TextField {...field} fullWidth required margin="dense" label={t('users.dialog.account_name')} helperText={t('users.dialog.without_employee_help')}
                    error={!!errors.accountName} slotProps={{ htmlInput: { maxLength: 50 } }}/>)}/>
              )}
              {!withoutEmployee && <Controller
                name="PER_Persona"
                control={control}
                rules={{ required: !isEdit && !withoutEmployee }}
                render={({ field }) => (
                  <Autocomplete
                    options={personas}
                    value={personas.find((person) => person.PER_Persona === field.value) ?? null}
                    onChange={(_, person) => field.onChange(person?.PER_Persona ?? '')}
                    getOptionLabel={(person) => `${personLabel(person)} (${person.PER_Email_Corporativo})`}
                    filterOptions={personFilter}
                    autoHighlight
                    openOnFocus={false}
                    disabled={isEdit}
                    isOptionEqualToValue={(option, selected) => option.PER_Persona === selected.PER_Persona}
                    noOptionsText={!isEdit && personCreate.canCreate && personText.trim().length >= 2
                      ? <InlineCreateButton label={t('inline_create.person', { name: personText.trim() })} onClick={() => personCreate.open(personText)} />
                      : nobodyFound(personText)}
                    onInputChange={(_, text, reason) => { if (reason === 'input' || reason === 'clear') setPersonText(text); }}
                    renderOption={(props, person) => (
                      <Box component="li" {...props} key={person.PER_Persona}>
                        <Stack spacing={0.25} sx={{ minWidth: 0 }}>
                          <Typography variant="body2" sx={{ fontWeight: 700 }}>{personLabel(person)}</Typography>
                          <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>
                            {person.PER_Email_Corporativo}
                          </Typography>
                        </Stack>
                      </Box>
                    )}
                    renderInput={(params) => (
                      <TextField
                        {...params}
                        fullWidth
                        margin="dense"
                        label={t('users.dialog.select_person')}
                        error={!!errors.PER_Persona}
                        required={!isEdit}
                      />
                    )}
                  />
                )}
              />}
              {!isEdit && !withoutEmployee && personCreate.canCreate && !personId && (
                <Box sx={{ mt: -0.5 }}>
                  <InlineCreateButton label={t('inline_create.person_new')} onClick={() => personCreate.open(personText)} />
                </Box>
              )}
              {personCreate.dialog}
              {!isEdit && personLine && <ContextCaption>{personLine}</ContextCaption>}
              {!isEdit && existingUser && (
                <ContextCaption tone="error" icon={ErrorOutlineIcon}>
                  {t('users.dialog.person_has_user', { username: existingUser.username })}
                </ContextCaption>
              )}

              <Controller
                name="USU_Username"
                control={control}
                rules={{ required: !isEdit, minLength: 4 }}
                render={({ field }) => (
                  <TextField
                    {...field}
                    fullWidth
                    margin="dense"
                    label={t('auth.username')}
                    disabled={isEdit}
                    autoComplete="off"
                    InputLabelProps={{ shrink: true }}
                    error={!!errors.USU_Username}
                    helperText={errors.USU_Username ? t('users.dialog.username_hint') : undefined}
                    required={!isEdit}
                  />
                )}
              />
              <SuggestionHint hint={usernameHint} />
              {isEdit && !withoutEmployee && (
                <Controller
                  name="PER_Email_Corporativo"
                  control={control}
                  rules={{ required: true, pattern: EMAIL_PATTERN }}
                  render={({ field }) => (
                    <TextField {...field} fullWidth required margin="dense" type="email" label={t('persons.col_email')}
                      error={!!errors.PER_Email_Corporativo} helperText={t('users.dialog.email_help')}/>
                  )}
                />
              )}
              {(isEdit || withoutEmployee) && (
                <Controller name="notificationEmail" control={control}
                  rules={{ validate: (v) => (v.trim() === '' ? !withoutEmployee : EMAIL_PATTERN.test(v.trim())) }}
                  render={({ field }) => (
                    <TextField {...field} fullWidth required={withoutEmployee} margin="dense" type="email" label={t('notification_email.title')}
                      error={!!errors.notificationEmail} helperText={t(withoutEmployee ? 'users.dialog.notification_email_help' : 'users.dialog.notification_email_optional')}
                      slotProps={{ htmlInput: { maxLength: 150 } }}/>)}/>
              )}
            </SectionCard>

            <SectionCard title={t('users.sections.permissions')}>
              <Controller
                name="USU_Rol"
                control={control}
                rules={{ required: true }}
                render={({ field }) => (
                  <TextField
                    {...field}
                    select
                    fullWidth
                    margin="dense"
                    required
                    label={t('users.dialog.select_role')}
                    error={!!errors.USU_Rol}
                  >
                    {roleOptions.map((option) => (
                      <MenuItem key={option} value={option}>{t(`users.roles.${option}`)}</MenuItem>
                    ))}
                  </TextField>
                )}
              />
              <SuggestionHint hint={roleHint} />
              {roleRequiresMfa && !usesSso && (
                <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 0.5 }}>
                  {t('users.dialog.role_requires_mfa')}
                </Typography>
              )}
            </SectionCard>

            {role !== '' && (
              <UserScopeSection control={control} errors={errors} isSuperAdmin={isSuperAdmin} isItAdmin={role === 'ADMIN_TI'} roleIsAlwaysGlobal={roleIsAlwaysGlobal}
                scopeGlobal={scopeGlobal} sedes={sedeOptions} loadingSedes={loadingSedes} hint={scopeHint} />
            )}

            <UserFunctionsSection control={control} role={role}/>

            <UserAuthSection control={control} errors={errors} isEdit={isEdit} ssoAvailable={!withoutEmployee || (isEdit && !!userToEdit?.USU_SSO_Habilitado)} authMethod={authMethod} ssoEnabled={ssoEnabled}
              password={password} username={username} policy={passwordPolicy} showPassword={showPassword}
              onToggleShowPassword={() => setShowPassword((v) => !v)} onGenerate={generate} />
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => onClose()} color="inherit">
            {t('common.cancel')}
          </Button>
          <Button type="submit" variant="contained" disabled={loading || (!isEdit && !!existingUser)}>
            {loading ? <CircularProgress size={24} /> : t('common.save')}
          </Button>
        </DialogActions>
      </form>
    </Dialog>
  );
};

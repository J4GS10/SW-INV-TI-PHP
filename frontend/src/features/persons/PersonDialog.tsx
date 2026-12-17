import { useEffect, useMemo, useState } from 'react';
import { Controller, useForm, type Resolver } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { issueText, personSchema } from '../../validation/schemas';
import { Alert, Autocomplete, Box, Button, CircularProgress, DialogActions, DialogContent, DialogTitle, MenuItem, Stack, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import client from '../../api/axios';
import { getApiErrorMessage } from '../../api/errors';
import { WORK_MODES, type PersonaResumen, type WorkMode } from '../../types/users';
import { personService, PersonaCreate, PersonaUpdate } from './personService';
import { DraftNotice, SectionCard, SedeField, SuggestionHint } from '../../components/ui';
import { useFormDraft } from '../../hooks/useFormDraft';
import { useSedes } from '../../hooks/useSedes';
import { useEntityContext } from '../../hooks/useEntityContext';
import { useSuggestion } from '../../hooks/useSuggestion';
import { suggestionService } from '../../api/suggestionService';
import { managerReason } from '../../utils/suggestionReasons';
import { companyDomain, mostCommon, suggestEmail } from '../../utils/autofill';
import { createSearchFilter } from '../../utils/autocomplete';
import { findNameDuplicates, splitFullName } from '../../utils/personas';
import { codeForIso } from '../../utils/phone';
import { PhoneField } from '../../components/ui/PhoneField';
import { CreatableField } from '../../components/ui/CreatableField';
import { Dialog } from '../../components/ui/Dialog';
import { withRowVersion } from '../../api/rowVersion';
import { usePermissions } from '../../hooks/usePermissions';
import { isNationalId } from '../../utils/nationalId';
import { NationalIdField, type NationalIdChange } from './NationalIdField';
interface Depto {
    DEP_Departamento: number;
    DEP_Nombre: string;
}
interface Cargo {
    CAR_Cargo: number;
    CAR_Nombre: string;
}
interface Props {
    open: boolean;
    persona?: PersonaResumen | null;
    onClose: (refresh?: boolean) => void;
    /** Alta: recibe la persona creada (p. ej. para seguir con el asistente de ingreso). */
    onCreated?: (persona: PersonaResumen) => void;
    /** Alta desde un selector: lo que se escribió ahí («Ana Pérez») llena los nombres. */
    initialName?: string;
    /** Alta desde un selector: ante un posible duplicado, permite elegir la persona que ya existe. */
    onUseExisting?: (persona: PersonaResumen) => void;
}
interface FormValues {
    PER_Primer_Nombre: string;
    PER_Segundo_Nombre: string;
    PER_Primer_Apellido: string;
    PER_Segundo_Apellido: string;
    PER_Employee_Code: string;
    PER_Email_Corporativo: string;
    PER_Telefono_Pais: string;
    PER_Telefono_Numero: string;
    DEP_Departamento: number | '';
    CAR_Cargo: number | '';
    PER_Jefe: string;
    SED_Sede: number | '';
    PER_Modalidad: WorkMode;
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
const TYPED_FIELDS = ['PER_Primer_Nombre', 'PER_Segundo_Nombre', 'PER_Primer_Apellido', 'PER_Segundo_Apellido', 'PER_Employee_Code', 'PER_Telefono_Numero'] as const;
const empty: FormValues = {
    PER_Primer_Nombre: '',
    PER_Segundo_Nombre: '',
    PER_Primer_Apellido: '',
    PER_Segundo_Apellido: '',
    PER_Employee_Code: '',
    PER_Email_Corporativo: '',
    PER_Telefono_Pais: '',
    PER_Telefono_Numero: '',
    DEP_Departamento: '',
    CAR_Cargo: '',
    PER_Jefe: '',
    SED_Sede: '',
    PER_Modalidad: 'PRESENCIAL',
};
export const PersonDialog = ({ open, persona, onClose, onCreated, initialName, onUseExisting }: Props) => {
    const { t } = useTranslation();
    const { enqueueSnackbar } = useSnackbar();
    const isEdit = !!persona;
    const { control, handleSubmit, reset, watch, setValue, formState: { errors, isDirty, dirtyFields } } = useForm<FormValues>({ mode: 'onChange', defaultValues: empty,
        // Las mismas reglas que el servidor (validation/schemas.ts), con el mensaje de cada campo.
        resolver: zodResolver(personSchema(!isEdit)) as unknown as Resolver<FormValues> });
    const [departamentos, setDeptos] = useState<Depto[]>([]);
    const [cargos, setCargos] = useState<Cargo[]>([]);
    const [personas, setPersonas] = useState<PersonaResumen[]>([]);
    const [saving, setSaving] = useState(false);
    // Fuera del formulario a propósito: un borrador no debe dejar el documento en el navegador.
    const [nationalId, setNationalId] = useState<NationalIdChange>(undefined);
    const nationalIdWrong = !!nationalId && !isNationalId(nationalId);
    // En un alta, las sugerencias (sede, correo) no cuentan: solo lo que la persona escribió.
    const typed = TYPED_FIELDS.some((field) => dirtyFields[field]);
    const draft = useFormDraft<FormValues>({
        form: 'person', record: persona?.PER_Persona, base: persona?.row_version, version: 3, values: watch(), dirty: !saving && (isEdit ? isDirty : typed), active: open,
        onRestore: (values) => reset(values, { keepDefaultValues: true }),
    });
    useEffect(() => {
        if (!open)
            return;
        Promise.all([
            client.get<Depto[]>('/org/departamentos'),
            client.get<Cargo[]>('/org/cargos'),
        ]).then(([d, c]) => { setDeptos(d.data); setCargos(c.data); })
            .catch(() => enqueueSnackbar(t('common.error_loading'), { variant: 'error' }));
        // El jefe es opcional: si la lista no carga, el formulario sigue funcionando.
        personService.list().then(setPersonas).catch(() => setPersonas([]));
    }, [open, enqueueSnackbar, t]);
    // Candidatos a jefe: personas activas, sin la persona que se edita.
    const jefeOptions = useMemo(() => personas.filter((p) => p.PER_Estado !== false && p.PER_Persona !== persona?.PER_Persona), [personas, persona]);
    // Sugerencias del departamento: al crear, o al moverla a otro departamento.
    const depId = watch('DEP_Departamento');
    const cargoId = watch('CAR_Cargo');
    const jefeId = watch('PER_Jefe');
    const suggestEnabled = !persona || depId !== (persona.DEP_Departamento ?? '');
    // Las sugerencias del departamento leen el padrón y sus áreas: quien crea cuentas (IAM) no las pide.
    const { canSeePeople, canAdminInventory } = usePermissions();
    const depCtx = useEntityContext(open && suggestEnabled && canSeePeople ? depId : null, suggestionService.departamento);
    const pending = depCtx.loading ? undefined : null;
    const cargoSug = depCtx.data?.cargo_sugerido;
    const cargoHint = useSuggestion<number | ''>({
        current: cargoId,
        empty: '',
        enabled: open && suggestEnabled,
        apply: (value) => setValue('CAR_Cargo', value, { shouldDirty: true, shouldValidate: value !== '' }),
        suggestion: cargoSug && cargos.some((c) => c.CAR_Cargo === cargoSug.CAR_Cargo)
            ? { value: cargoSug.CAR_Cargo, label: cargoSug.nombre, reason: t('suggestions.reasons.position_department') }
            : pending,
    });
    const jefeSug = depCtx.data?.jefe_sugerido;
    const jefeHint = useSuggestion<string>({
        current: jefeId,
        empty: '',
        enabled: open && suggestEnabled,
        apply: (value) => setValue('PER_Jefe', value, { shouldDirty: true }),
        suggestion: jefeSug && jefeSug.PER_Persona !== persona?.PER_Persona
            ? { value: jefeSug.PER_Persona, label: jefeSug.nombre ?? '', reason: managerReason(t, jefeSug.origen) }
            : pending,
    });
    // Alta: correo «nombre.apellido@dominio» con el dominio más usado en la empresa, sin repetir uno existente.
    const firstName = watch('PER_Primer_Nombre');
    const firstLastName = watch('PER_Primer_Apellido');
    const secondLastName = watch('PER_Segundo_Apellido');
    const emailId = watch('PER_Email_Corporativo');
    const domain = useMemo(() => companyDomain(personas.map((p) => p.PER_Email_Corporativo)), [personas]);
    const emailSug = useMemo(() => suggestEmail({ firstName, firstLastName, secondLastName }, domain, personas.map((p) => p.PER_Email_Corporativo)),
        [firstName, firstLastName, secondLastName, domain, personas]);
    const emailHint = useSuggestion<string>({
        current: emailId,
        empty: '',
        enabled: open && !isEdit,
        apply: (value) => setValue('PER_Email_Corporativo', value, { shouldDirty: true, shouldValidate: value !== '' }),
        suggestion: emailSug ? { value: emailSug, label: emailSug, reason: t('suggestions.reasons.email_name', { domain }) } : null,
    });
    // Alta con el cargo elegido primero: el departamento donde más se repite ese cargo (y con él, el jefe).
    const depFromPosition = useMemo(() => cargoId === '' ? null
        : mostCommon(personas.filter((p) => p.PER_Estado !== false && p.CAR_Cargo === cargoId).map((p) => p.DEP_Departamento)),
        [cargoId, personas]);
    const depHint = useSuggestion<number | ''>({
        current: depId,
        empty: '',
        enabled: open && !isEdit,
        apply: (value) => setValue('DEP_Departamento', value, { shouldDirty: true, shouldValidate: value !== '' }),
        suggestion: depFromPosition !== null && departamentos.some((d) => d.DEP_Departamento === depFromPosition)
            ? { value: depFromPosition, label: departamentos.find((d) => d.DEP_Departamento === depFromPosition)?.DEP_Nombre, reason: t('suggestions.reasons.department_position') }
            : null,
    });
    // Sede: la del área habitual del departamento o, con una sola sede, esa.
    const sedeId = watch('SED_Sede');
    const { sedes, loading: loadingSedes, unica } = useSedes(open);
    // El teléfono se propone con el código del país de la sede elegida.
    const phoneCountry = codeForIso(sedes.find((s) => s.SED_Sede === sedeId)?.pais_iso);
    const sedeDep = depCtx.data?.sede_sugerida;
    const sedeHint = useSuggestion<number | ''>({
        current: sedeId,
        empty: '',
        enabled: open && !persona,
        apply: (value) => setValue('SED_Sede', value, { shouldDirty: true, shouldValidate: value !== '' }),
        suggestion: depCtx.loading || loadingSedes ? undefined
            : sedeDep && sedes.some((s) => s.SED_Sede === sedeDep.SED_Sede)
                ? { value: sedeDep.SED_Sede, label: sedeDep.nombre, reason: t(`scope.reasons.${sedeDep.origen === 'alcance' ? 'only_sede' : 'department_area'}`) }
                : unica ? { value: unica.SED_Sede, label: unica.SED_Nombre, reason: t('scope.reasons.only_sede') } : null,
    });
    useEffect(() => {
        if (!open)
            return;
        setNationalId(undefined);
        if (persona) {
            reset({
                PER_Employee_Code: persona.PER_Employee_Code ?? '',
                PER_Primer_Nombre: persona.PER_Primer_Nombre,
                PER_Segundo_Nombre: persona.PER_Segundo_Nombre ?? '',
                PER_Primer_Apellido: persona.PER_Primer_Apellido,
                PER_Segundo_Apellido: persona.PER_Segundo_Apellido ?? '',
                PER_Email_Corporativo: persona.PER_Email_Corporativo,
                PER_Telefono_Pais: persona.PER_Telefono_Pais ?? '',
                PER_Telefono_Numero: persona.PER_Telefono_Numero ?? '',
                DEP_Departamento: persona.DEP_Departamento ?? '',
                CAR_Cargo: persona.CAR_Cargo ?? '',
                PER_Jefe: persona.PER_Jefe ?? '',
                SED_Sede: persona.SED_Sede ?? '',
                PER_Modalidad: persona.PER_Modalidad ?? 'PRESENCIAL',
            });
        }
        else {
            const names = splitFullName(initialName ?? '');
            reset({ ...empty, PER_Primer_Nombre: names.firstName, PER_Segundo_Nombre: names.secondName,
                PER_Primer_Apellido: names.firstLastName, PER_Segundo_Apellido: names.secondLastName });
        }
    }, [open, persona, reset, initialName]);
    // El correo de quien tiene cuenta se cambia en Usuarios, y el de Active Directory, allá.
    const emailManagedBy = useEntityContext(open && isEdit ? persona?.PER_Persona : null, suggestionService.persona).data?.email_managed_by ?? null;
    // Posible duplicado: otra persona activa con el mismo nombre y primer apellido.
    const duplicates = useMemo(() => findNameDuplicates(personas, firstName, firstLastName, persona?.PER_Persona),
        [personas, firstName, firstLastName, persona]);
    const createDepartment = async (name: string) => {
        const { data } = await client.post<Depto>('/org/departamentos', { DEP_Nombre: name });
        setDeptos((all) => [...all.filter((d) => d.DEP_Departamento !== data.DEP_Departamento), data]);
        return { id: data.DEP_Departamento, label: data.DEP_Nombre };
    };
    const createPosition = async (name: string) => {
        const { data } = await client.post<Cargo>('/org/cargos', { CAR_Nombre: name });
        setCargos((all) => [...all.filter((c) => c.CAR_Cargo !== data.CAR_Cargo), data]);
        return { id: data.CAR_Cargo, label: data.CAR_Nombre };
    };
    const onSubmit = async (data: FormValues) => {
        setSaving(true);
        try {
            const payload: PersonaCreate = {
                PER_Primer_Nombre: data.PER_Primer_Nombre.trim(),
                PER_Segundo_Nombre: data.PER_Segundo_Nombre.trim() || undefined,
                PER_Primer_Apellido: data.PER_Primer_Apellido.trim(),
                PER_Segundo_Apellido: data.PER_Segundo_Apellido.trim() || undefined,
                PER_Email_Corporativo: data.PER_Email_Corporativo.trim(),
                PER_Employee_Code: data.PER_Employee_Code.trim() || null,
                ...(nationalId === undefined ? {} : { national_id: nationalId }),
                // País y número viajan juntos; sin número, los dos quedan vacíos (el servidor borra el teléfono).
                PER_Telefono_Pais: data.PER_Telefono_Numero ? (data.PER_Telefono_Pais || phoneCountry) : null,
                PER_Telefono_Numero: data.PER_Telefono_Numero || null,
                DEP_Departamento: Number(data.DEP_Departamento),
                CAR_Cargo: Number(data.CAR_Cargo),
                PER_Jefe: data.PER_Jefe || null,
                SED_Sede: data.SED_Sede === '' ? null : Number(data.SED_Sede),
                PER_Modalidad: data.PER_Modalidad || 'PRESENCIAL',
            };
            if (isEdit && persona) {
                await personService.update(persona.PER_Persona, withRowVersion(payload as PersonaUpdate, persona));
                enqueueSnackbar(t('common.success_update'), { variant: 'success' });
            }
            else {
                const creada = await personService.create(payload as PersonaCreate);
                enqueueSnackbar(t('common.success_create'), { variant: 'success' });
                onCreated?.(creada);
            }
            draft.clear();
            onClose(true);
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
        }
        finally {
            setSaving(false);
        }
    };
    return (<Dialog open={open} onClose={() => onClose()} onDiscard={draft.discard} maxWidth="sm" fullWidth>
      <DialogTitle>
        {isEdit ? t('common.edit') : t('persons.new')}
      </DialogTitle>
      {/* Abierto encima de otro formulario (alta desde un selector): el envío de React cruza el portal y no debe enviar el de abajo. */}
      <form onSubmit={(e) => { e.stopPropagation(); void handleSubmit(onSubmit)(e); }}>
        <DialogContent dividers>
          <DraftNotice draft={draft}/>
          <Stack spacing={2}>
            {persona?.PER_AD_GUID && (<Typography variant="body2" color="text.secondary" sx={{ mb: 0 }}>{t('persons.ad_managed_note')}</Typography>)}
            {duplicates.length > 0 && (<Alert severity="warning" data-testid="person-duplicates">
                <Typography variant="body2" gutterBottom>{t('persons.possible_duplicate')}</Typography>
                <Stack spacing={0.5}>
                  {duplicates.slice(0, 3).map((p) => (<Stack key={p.PER_Persona} direction="row" spacing={1} alignItems="center" flexWrap="wrap" useFlexGap>
                      <Typography variant="body2" sx={{ fontWeight: 700 }}>{personLabel(p)}</Typography>
                      <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{p.PER_Email_Corporativo}</Typography>
                      {onUseExisting && <Button size="small" onClick={() => { draft.discard(); onUseExisting(p); }}>{t('persons.use_existing')}</Button>}
                    </Stack>))}
                </Stack>
              </Alert>)}
            <SectionCard title={t('persons.sections.personal')}>
              <Stack spacing={2}>
                <Stack direction="row" spacing={2}>
                  <Controller name="PER_Primer_Nombre" control={control} rules={{ required: true, minLength: 2 }} render={({ field }) => (<TextField {...field} fullWidth label={t('persons.first_name')} error={!!errors.PER_Primer_Nombre} helperText={issueText(t, errors.PER_Primer_Nombre?.message)} required/>)}/>
                  <Controller name="PER_Segundo_Nombre" control={control} render={({ field }) => (<TextField {...field} fullWidth label={t('persons.second_name')} error={!!errors.PER_Segundo_Nombre} helperText={issueText(t, errors.PER_Segundo_Nombre?.message)}/>)}/>
                </Stack>
                <Stack direction="row" spacing={2}>
                  <Controller name="PER_Primer_Apellido" control={control} rules={{ required: true, minLength: 2 }} render={({ field }) => (<TextField {...field} fullWidth label={t('persons.first_lastname')} error={!!errors.PER_Primer_Apellido} helperText={issueText(t, errors.PER_Primer_Apellido?.message)} required/>)}/>
                  <Controller name="PER_Segundo_Apellido" control={control} render={({ field }) => (<TextField {...field} fullWidth label={t('persons.second_lastname')} error={!!errors.PER_Segundo_Apellido} helperText={issueText(t, errors.PER_Segundo_Apellido?.message)}/>)}/>
                </Stack>
              </Stack>
            </SectionCard>
            <SectionCard title={t('persons.sections.identification')}>
              <Stack spacing={2}>
                <Controller name="PER_Employee_Code" control={control} render={({ field }) => (<TextField {...field} fullWidth label={t('persons.employee_code')} error={!!errors.PER_Employee_Code}
                  helperText={issueText(t, errors.PER_Employee_Code?.message) ?? t('persons.employee_code_help')} inputProps={{ maxLength: 30 }}/>)}/>
                {canAdminInventory && <NationalIdField key={persona?.PER_Persona ?? 'new'} personId={persona?.PER_Persona} savedCountry={persona?.PER_National_Id_Country} hint={persona?.PER_National_Id_Hint}
                  siteCountry={sedes.find((s) => s.SED_Sede === sedeId)?.pais_iso} value={nationalId} onChange={setNationalId}/>}
              </Stack>
            </SectionCard>
            <SectionCard title={t('persons.sections.contact')}>
              <Stack spacing={2}>
                <Box>
                {emailManagedBy ? (<>
                  <Typography variant="caption" color="text.secondary">{t('persons.col_email')}</Typography>
                  <Typography variant="body1" sx={{ overflowWrap: 'anywhere' }}>{persona?.PER_Email_Corporativo}</Typography>
                  <Typography variant="caption" color="text.secondary">{t(`persons.email_managed_by.${emailManagedBy}`)}</Typography>
                </>) : <Controller name="PER_Email_Corporativo" control={control} rules={{ required: true, pattern: /^[^\s@]+@[^\s@]+\.[^\s@]+$/ }} render={({ field }) => (<TextField {...field} fullWidth type="email" label={t('persons.col_email')} error={!!errors.PER_Email_Corporativo} helperText={issueText(t, errors.PER_Email_Corporativo?.message)} required/>)}/>}
                <SuggestionHint hint={emailHint}/>
                </Box>
                <PhoneField label={t('persons.col_phone')} country={watch('PER_Telefono_Pais') || phoneCountry} number={watch('PER_Telefono_Numero') ?? ''}
                  onChange={(pais, numero) => {
                    setValue('PER_Telefono_Pais', pais, { shouldDirty: true });
                    setValue('PER_Telefono_Numero', numero, { shouldDirty: true });
                  }}
                  helperText={t('phone.help_site')}/>
              </Stack>
            </SectionCard>
            <SectionCard title={t('persons.sections.organization')}>
              <Stack spacing={2}>
              <Stack direction="row" spacing={2} alignItems="flex-start">
                <Box sx={{ flex: 1, minWidth: 0 }}>
                <Controller name="DEP_Departamento" control={control} rules={{ required: true }} render={({ field }) => (<CreatableField label={t('persons.department')} required minLength={3} value={field.value} onChange={field.onChange}
                  options={departamentos.map((x) => ({ id: x.DEP_Departamento, label: x.DEP_Nombre }))} onCreate={canAdminInventory ? createDepartment : undefined}
                  error={!!errors.DEP_Departamento} helperText={issueText(t, errors.DEP_Departamento?.message)}/>)}/>
                <SuggestionHint hint={depHint}/>
                </Box>
                <Box sx={{ flex: 1, minWidth: 0 }}>
                <Controller name="CAR_Cargo" control={control} rules={{ required: true }} render={({ field }) => (<CreatableField label={t('persons.position')} required minLength={3} value={field.value} onChange={field.onChange}
                  options={cargos.map((x) => ({ id: x.CAR_Cargo, label: x.CAR_Nombre }))} onCreate={canAdminInventory ? createPosition : undefined}
                  error={!!errors.CAR_Cargo} helperText={issueText(t, errors.CAR_Cargo?.message)}/>)}/>
                <SuggestionHint hint={cargoHint}/>
                </Box>
              </Stack>
              <Box>
                <Controller name="PER_Jefe" control={control} render={({ field }) => (<Autocomplete options={jefeOptions} value={jefeOptions.find((p) => p.PER_Persona === field.value) ?? null} onChange={(_, p) => field.onChange(p?.PER_Persona ?? '')} getOptionLabel={(p) => `${personLabel(p)} (${p.PER_Email_Corporativo})`} filterOptions={personFilter} autoHighlight openOnFocus={false} isOptionEqualToValue={(option, selected) => option.PER_Persona === selected.PER_Persona} noOptionsText={t('common.type_to_search')} renderOption={(props, p) => (<Box component="li" {...props} key={p.PER_Persona}>
                        <Stack spacing={0.25} sx={{ minWidth: 0 }}>
                          <Typography variant="body2" sx={{ fontWeight: 700 }}>{personLabel(p)}</Typography>
                          <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>{p.PER_Email_Corporativo}</Typography>
                        </Stack>
                      </Box>)} renderInput={(params) => (<TextField {...params} fullWidth label={t('persons.manager')} helperText={persona?.PER_AD_GUID ? t('persons.manager_ad_note') : undefined}/>)}/>)}/>
                <SuggestionHint hint={jefeHint}/>
              </Box>
              <Box>
                <Controller name="SED_Sede" control={control} rules={{ required: !isEdit }} render={({ field }) => (<SedeField value={field.value} onChange={field.onChange} sedes={sedes} loading={loadingSedes} required={!isEdit} error={!!errors.SED_Sede} helperText={sedeHint ? undefined : t('scope.person_sede_help')}/>)}/>
                <SuggestionHint hint={sedeHint}/>
              </Box>
              <Controller name="PER_Modalidad" control={control} render={({ field }) => (
                <TextField select fullWidth label={t('persons.work_mode')} value={field.value ?? 'PRESENCIAL'} onChange={field.onChange}
                  helperText={t('persons.work_mode_help')}>
                  {WORK_MODES.map((m) => <MenuItem key={m} value={m}>{t(`persons.work_modes.${m}`)}</MenuItem>)}
                </TextField>)}/>
              </Stack>
            </SectionCard>
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => onClose()}>{t('common.cancel')}</Button>
          <Button type="submit" variant="contained" disabled={saving || nationalIdWrong}>
            {saving ? <CircularProgress size={20}/> : t('common.save')}
          </Button>
        </DialogActions>
      </form>
    </Dialog>);
};

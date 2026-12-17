import { useEffect, useMemo, useRef, useState } from 'react';
import { useFormDraft } from '../../hooks/useFormDraft';
import { median, mostCommon } from '../../utils/autofill';
import { useForm, type Resolver } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { consumableSchema, issueText } from '../../validation/schemas';
import { Autocomplete, Box, Chip, DialogTitle, DialogContent, DialogActions, Button, TextField, CircularProgress, Stack } from '@mui/material';
import { catalogService } from '../catalogs/catalogService';
import type { Modelo } from '../../types/catalogs';
import { useTranslation } from 'react-i18next';
import { DraftNotice, MoneyField, SectionCard, SedeField, SuggestionHint } from '../../components/ui';
import { DEFAULT_CURRENCY } from '../../utils/currency';
import { useSedes } from '../../hooks/useSedes';
import { useSuggestion } from '../../hooks/useSuggestion';
import { useSnackbar } from 'notistack';
import { getApiErrorDetail, getApiErrorMessage } from '../../api/errors';
import { consumableService } from './consumableService';
import { Consumible, ConsumibleCreate } from '../../types/consumables';
import { CatalogField } from '../../components/CatalogField';
import { useCatalogo } from '../../hooks/useCatalogo';
import { Dialog } from '../../components/ui/Dialog';
import { withRowVersion } from '../../api/rowVersion';
import { usePermissions } from '../../hooks/usePermissions';
import { ConsumableThresholdFields } from './ConsumableThresholdFields';
import { EMPTY_THRESHOLDS, type ThresholdValues } from './consumableThresholds';
interface Props {
    open: boolean;
    onClose: (refresh?: boolean) => void;
    toEdit?: Consumible | null;
}
const umbralesDe = (c?: Consumible | null): ThresholdValues => c ? {
    CON_Stock_Objetivo: c.CON_Stock_Objetivo ?? null, CON_Minimo_Porcentaje: c.CON_Minimo_Porcentaje ?? null,
    CON_Tipo_Cartucho: c.CON_Tipo_Cartucho ?? null, CON_Aviso_Nivel: c.CON_Aviso_Nivel ?? null,
} : EMPTY_THRESHOLDS;
interface ConsumibleFormValues {
    CON_Nombre: string;
    CON_Descripcion: string;
    CON_Stock_Minimo: string | number;
    CON_Stock_Actual?: string | number;
}
interface ConsumableDraft {
    form: ConsumibleFormValues;
    categoria: number | null;
    unidad: number | null;
    sede: number | '';
    costoInicial: string;
    moneda: string;
    compatibles: number[];
    umbrales?: ThresholdValues;
}
export const ConsumableDialog = ({ open, onClose, toEdit }: Props) => {
    const { t } = useTranslation();
    const { canSeeCosts } = usePermissions();
    const { enqueueSnackbar } = useSnackbar();
    const isEdit = !!toEdit;
    const { register, handleSubmit, reset, watch, setValue, formState: { errors, isDirty, dirtyFields } } = useForm<ConsumibleFormValues>({ mode: 'onChange',
        resolver: zodResolver(consumableSchema) as unknown as Resolver<ConsumibleFormValues> });
    // Consumibles ya registrados: de los de la misma categoría salen unidad, mínimo y bodega habituales.
    const [existing, setExisting] = useState<Consumible[]>([]);
    // Categoría y unidad del catálogo (la unidad por defecto es «Unidad»).
    const [categoria, setCategoria] = useState<number | null>(null);
    const [unidad, setUnidad] = useState<number | null>(null);
    const { items: unidades } = useCatalogo('unidades-medida');
    const [loading, setLoading] = useState(false);
    // Bodega (sede) donde se almacena; con una sola sede se prellena.
    const [sede, setSede] = useState<number | ''>('');
    // Costo del saldo inicial (valoriza el stock desde el primer día).
    const [costoInicial, setCostoInicial] = useState('');
    const [moneda, setMoneda] = useState<string>(DEFAULT_CURRENCY);
    // Modelos de equipo compatibles (tóner → impresoras): guían la salida a un equipo.
    const [modelos, setModelos] = useState<Modelo[]>([]);
    const [compatibles, setCompatibles] = useState<number[]>([]);
    // Mínimo en % de un objetivo, cartucho y % de aviso de tinta (mejora 11).
    const [umbrales, setUmbrales] = useState<ThresholdValues>(EMPTY_THRESHOLDS);
    const { sedes, loading: loadingSedes, unica } = useSedes(open);
    const sameCategory = useMemo(() => categoria === null ? [] : existing.filter((c) => c.CON_Activo !== false && c.CCO_Categoria === categoria), [categoria, existing]);
    const sedeOfCategory = mostCommon(sameCategory.map((c) => c.SED_Sede ?? null));
    const sedeCategoryName = sedes.find((s) => s.SED_Sede === sedeOfCategory)?.SED_Nombre;
    const sedeHint = useSuggestion<number | ''>({
        current: sede,
        empty: '',
        enabled: open && !isEdit,
        apply: setSede,
        suggestion: loadingSedes ? undefined : unica
            ? { value: unica.SED_Sede, label: unica.SED_Nombre, reason: t('scope.reasons.only_sede') }
            : sedeOfCategory !== null && sedeCategoryName
                ? { value: sedeOfCategory, label: sedeCategoryName, reason: t('suggestions.reasons.sede_category') }
                : null,
    });
    const defaultUnit = unidades.find((u) => u.codigo === 'UNIDAD')?.id ?? null;
    const unitOfCategory = mostCommon(sameCategory.map((c) => c.UME_Unidad ?? null));
    const unitHint = useSuggestion<number | null>({
        current: unidad,
        empty: defaultUnit,
        enabled: open && !isEdit,
        apply: setUnidad,
        suggestion: unitOfCategory !== null && unidades.some((u) => u.id === unitOfCategory)
            ? { value: unitOfCategory, label: unidades.find((u) => u.id === unitOfCategory)?.nombre, reason: t('suggestions.reasons.unit_category') }
            : null,
    });
    const minimumOfCategory = median(sameCategory.map((c) => Number(c.CON_Stock_Minimo)));
    const minimumHint = useSuggestion<number>({
        current: Number(watch('CON_Stock_Minimo') ?? 0),
        empty: 0,
        enabled: open && !isEdit,
        apply: (value) => setValue('CON_Stock_Minimo', value, { shouldDirty: true }),
        suggestion: minimumOfCategory !== null && minimumOfCategory > 0
            ? { value: minimumOfCategory, label: String(minimumOfCategory), reason: t('suggestions.reasons.minimum_category') }
            : null,
    });
    // Borrador: lo escrito más categoría, unidad, bodega, costo inicial y compatibles.
    const restored = useRef(false);
    const changedState = isEdit
        ? categoria !== (toEdit?.CCO_Categoria ?? null) || unidad !== (toEdit?.UME_Unidad ?? null) || sede !== (toEdit?.SED_Sede ?? '')
            || JSON.stringify(umbrales) !== JSON.stringify(umbralesDe(toEdit))
        : costoInicial !== '' || compatibles.length > 0 || JSON.stringify(umbrales) !== JSON.stringify(EMPTY_THRESHOLDS);
    const typed = isEdit ? isDirty : !!(dirtyFields.CON_Nombre || dirtyFields.CON_Descripcion || dirtyFields.CON_Stock_Actual);
    const draft = useFormDraft<ConsumableDraft>({
        form: 'consumable', record: toEdit?.CON_Consumible, base: toEdit?.row_version, version: 2, active: open, dirty: !loading && (typed || changedState),
        values: { form: watch(), categoria, unidad, sede, costoInicial, moneda, compatibles, umbrales },
        onRestore: (values) => {
            restored.current = true;
            reset(values.form, { keepDefaultValues: true });
            setCategoria(values.categoria);
            setUnidad(values.unidad);
            setSede(values.sede);
            setCostoInicial(values.costoInicial);
            setMoneda(values.moneda);
            setCompatibles(values.compatibles);
            setUmbrales(values.umbrales ?? EMPTY_THRESHOLDS);
        },
    });
    useEffect(() => {
        if (!open)
            return;
        restored.current = false;
        setSede(toEdit?.SED_Sede ?? '');
        setCategoria(toEdit?.CCO_Categoria ?? null);
        setUnidad(toEdit?.UME_Unidad ?? null);
        setCompatibles([]);
        setUmbrales(umbralesDe(toEdit));
        catalogService.getModelosFlat().then(setModelos).catch(() => setModelos([]));
        if (!toEdit) consumableService.list().then(setExisting).catch(() => setExisting([]));
        if (toEdit) {
            consumableService.compatibles(toEdit.CON_Consumible).then((c) => { if (!restored.current) setCompatibles(c.map((x) => x.MOD_Modelo)); })
                .catch(() => setCompatibles([]));
            reset({
                CON_Nombre: toEdit.CON_Nombre,
                CON_Descripcion: toEdit.CON_Descripcion ?? '',
                CON_Stock_Minimo: toEdit.CON_Stock_Minimo,
            });
        }
        else {
            reset({ CON_Nombre: '', CON_Descripcion: '', CON_Stock_Minimo: 0, CON_Stock_Actual: 0 });
            setCostoInicial('');
            setMoneda(DEFAULT_CURRENCY);
        }
    }, [open, toEdit, reset]);
    useEffect(() => {
        // Alta: la unidad por defecto es «Unidad» (el campo es obligatorio).
        if (open && !toEdit && unidad === null) setUnidad(unidades.find((u) => u.codigo === 'UNIDAD')?.id ?? null);
    }, [open, toEdit, unidad, unidades]);
    const onSubmit = async (data: ConsumibleFormValues) => {
        setLoading(true);
        try {
            if (sede === '' && !isEdit) {
                enqueueSnackbar(t('scope.sede_required'), { variant: 'warning' });
                return;
            }
            if (unidad === null) {
                enqueueSnackbar(t('consumables.unit_required'), { variant: 'warning' });
                return;
            }
            const payload: ConsumibleCreate = {
                ...data,
                CCO_Categoria: categoria,
                UME_Unidad: unidad,
                CON_Unidad: unidades.find((u) => u.id === unidad)?.nombre.toLowerCase().slice(0, 20) ?? 'unidad',
                CON_Stock_Minimo: Number(data.CON_Stock_Minimo),
                CON_Stock_Actual: Number(data.CON_Stock_Actual ?? 0),
                SED_Sede: sede === '' ? null : Number(sede),
                ...umbrales,
            };
            if (!isEdit && costoInicial !== '' && Number(payload.CON_Stock_Actual) > 0) {
                payload.CON_Costo_Unitario = costoInicial;
                payload.CON_Moneda = moneda;
            }
            if (isEdit && toEdit) {
                const updatePayload: Partial<ConsumibleCreate> = { ...payload };
                delete updatePayload.CON_Stock_Actual;
                await consumableService.update(toEdit.CON_Consumible, withRowVersion(updatePayload, toEdit));
                await consumableService.setCompatibles(toEdit.CON_Consumible, compatibles);
                enqueueSnackbar(t('common.success_update'), { variant: 'success' });
            }
            else {
                const creado = await consumableService.create(payload);
                if (compatibles.length) await consumableService.setCompatibles(creado.CON_Consumible, compatibles);
                enqueueSnackbar(t('consumables.created'), { variant: 'success' });
            }
            draft.clear();
            onClose(true);
        }
        catch (err: unknown) {
            const code = getApiErrorDetail(err);
            const msg = code === 'CONSUMABLE_ALREADY_EXISTS'
                ? t('consumables.error_exists')
                : getApiErrorMessage(err, t('common.error_generic'));
            enqueueSnackbar(msg, { variant: 'error' });
        }
        finally {
            setLoading(false);
        }
    };
    return (<Dialog open={open} onClose={() => onClose()} onDiscard={draft.discard} maxWidth="sm" fullWidth>
      <DialogTitle>{isEdit ? t('common.edit') : t('consumables.new_title')}</DialogTitle>
      <form onSubmit={handleSubmit(onSubmit)}>
        <DialogContent>
          <DraftNotice draft={draft}/>
          <Stack spacing={2}>
          <SectionCard title={t('consumables.sections.general')}>
          <TextField autoFocus required fullWidth margin="dense" label={t('consumables.field_name')} {...register('CON_Nombre', { required: true, minLength: 2 })} error={!!errors.CON_Nombre} helperText={issueText(t, errors.CON_Nombre?.message)}/>
          <TextField fullWidth margin="dense" label={t('consumables.field_description')} {...register('CON_Descripcion')}
            error={!!errors.CON_Descripcion} helperText={issueText(t, errors.CON_Descripcion?.message)}/>
          <Stack direction="row" spacing={2}>
            <CatalogField clave="categorias-consumible" label={t('consumables.field_category')}
              value={categoria} onChange={(v) => setCategoria(v as number | null)}/>
            <Box sx={{ flex: 1, minWidth: 0 }}>
            <CatalogField clave="unidades-medida" label={t('consumables.field_unit')} required
              value={unidad} onChange={(v) => setUnidad(v as number | null)}/>
            <SuggestionHint hint={unitHint}/>
            </Box>
          </Stack>
          <SedeField margin="dense" required={!isEdit} value={sede} onChange={setSede} sedes={sedes} loading={loadingSedes} label={t('scope.warehouse_sede')} helperText={sedeHint ? undefined : t('scope.consumable_sede_help')}/>
          <SuggestionHint hint={sedeHint}/>
          </SectionCard>
          <SectionCard title={t('consumables.sections.stock')}>
          {/* Cada campo con su ancho mínimo: el costo con su moneda no deja sin sitio a los demás. */}
          <Box sx={{ display: 'grid', columnGap: 2, gridTemplateColumns: { xs: '1fr', sm: isEdit ? '1fr' : 'repeat(2, minmax(0, 1fr))' } }}>
            <Box sx={{ minWidth: 0 }}>
            <TextField fullWidth margin="dense" type="number" label={t('consumables.field_min')} slotProps={{ inputLabel: { shrink: true }, htmlInput: { inputMode: 'numeric' } }} {...register('CON_Stock_Minimo', { required: true, min: 0 })}
              error={!!errors.CON_Stock_Minimo} helperText={issueText(t, errors.CON_Stock_Minimo?.message)}/>
            <SuggestionHint hint={minimumHint}/>
            </Box>
            {!isEdit && (<TextField fullWidth margin="dense" type="number" label={t('consumables.field_initial')} slotProps={{ htmlInput: { inputMode: 'numeric' } }} {...register('CON_Stock_Actual', { required: true, min: 0 })}
              error={!!errors.CON_Stock_Actual} helperText={issueText(t, errors.CON_Stock_Actual?.message)}/>)}
            {!isEdit && canSeeCosts && (<MoneyField fullWidth margin="dense" sx={{ gridColumn: { sm: '1 / -1' } }} label={t('consumables.initial_cost')} helperText={t('consumables.initial_cost_help')}
                value={costoInicial} onChange={setCostoInicial} currency={moneda} onCurrencyChange={setMoneda}/>)}
          </Box>
          <ConsumableThresholdFields value={umbrales} onChange={setUmbrales} fixedMinimum={Number(watch('CON_Stock_Minimo') ?? 0) || 0}/>
          </SectionCard>
          <SectionCard title={t('consumables.compatible_title')} subtitle={t('consumables.compatible_help')}>
            <Autocomplete multiple options={modelos} value={modelos.filter((m) => compatibles.includes(m.MOD_Modelo))}
              getOptionLabel={(m) => `${(m as Modelo & { MAR_Nombre?: string }).MAR_Nombre ?? ''} ${m.MOD_Nombre}`.trim()}
              isOptionEqualToValue={(a, b) => a.MOD_Modelo === b.MOD_Modelo}
              onChange={(_, v) => setCompatibles(v.map((m) => m.MOD_Modelo))}
              renderTags={(v, getTagProps) => v.map((m, i) => <Chip {...getTagProps({ index: i })} key={m.MOD_Modelo} size="small" label={m.MOD_Nombre}/>)}
              renderInput={(params) => <TextField {...params} margin="dense" label={t('consumables.compatible_models')}/>}/>
          </SectionCard>
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => onClose()} color="inherit">{t('common.cancel')}</Button>
          <Button type="submit" variant="contained" disabled={loading}>
            {loading ? <CircularProgress size={24}/> : t('common.save')}
          </Button>
        </DialogActions>
      </form>
    </Dialog>);
};

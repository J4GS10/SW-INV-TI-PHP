import type { ElementType } from 'react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { Box, Button, Chip, CircularProgress, IconButton, InputAdornment, ListSubheader, MenuItem, Stack, TextField, Tooltip, Typography } from '@mui/material';
import { alpha, useTheme } from '@mui/material/styles';
import AddIcon from '@mui/icons-material/Add';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import MemoryIcon from '@mui/icons-material/Memory';
import ComputerIcon from '@mui/icons-material/Computer';
import StorageIcon from '@mui/icons-material/Storage';
import ShieldIcon from '@mui/icons-material/ShieldOutlined';
import LanIcon from '@mui/icons-material/LanOutlined';
import SourceIcon from '@mui/icons-material/SourceOutlined';
import DnsIcon from '@mui/icons-material/DnsOutlined';
import { useTranslation } from 'react-i18next';
import { useConfirm } from '../../components/confirm-context';
import { useSnackbar } from 'notistack';
import { EmptyState, SectionCard } from '../../components/ui';
import { getApiErrorDetail, getApiErrorMessage } from '../../api/errors';
import { assetService, type Especificacion, type TipoEspecificacion } from './assetService';
import { normalizeName } from './assetDetailHelpers';
import { ComponentField } from '../component-catalog/ComponentField';
import { useCatalogSpecTypes } from '../component-catalog/useComponents';
import { catalogoConfigService, type EspecificacionTipo } from '../../api/catalogoService';

type SpecGroupKey = 'hardware' | 'system' | 'security' | 'network' | 'source' | 'other';

interface SpecSection {
    key: SpecGroupKey;
    icon: ElementType;
}

/** Display order of the groups; each group's title and hint are `assets.specs.sections.<key>[_hint]`. */
const SECTIONS: SpecSection[] = [
    { key: 'hardware', icon: StorageIcon },
    { key: 'system', icon: ComputerIcon },
    { key: 'security', icon: ShieldIcon },
    { key: 'network', icon: LanIcon },
    { key: 'source', icon: SourceIcon },
    { key: 'other', icon: DnsIcon },
];

const GROUP_OF: Record<string, SpecGroupKey> = Object.fromEntries([
    ...['ram', 'almacenamiento', 'procesador', 'tarjeta grafica', 'memoria detalle', 'discos', 'volumenes', 'generacion cpu', 'nucleos hilos']
        .map((n) => [n, 'hardware']),
    ...['sistema operativo', 'version so', 'build so', 'arquitectura'].map((n) => [n, 'system']),
    ...['tpm', 'aptitud windows 11', 'detalle windows 11', 'agentes seguridad', 'detalle agentes'].map((n) => [n, 'security']),
    ...['mac principal', 'red', 'teamviewer id'].map((n) => [n, 'network']),
    ...['fuente inventario', 'fecha inventario', 'usuario detectado', 'perfiles usuario'].map((n) => [n, 'source']),
]);

const specGroup = (name: string): SpecGroupKey => GROUP_OF[normalizeName(name)] ?? 'other';
/**
 * How each specification is written, as the server checks it: the rule of the asset's own type first and, for one
 * that type does not ask for, the rule another type gives it (a closed list gathers every type's values).
 */
const rulesFor = (all: Record<string, EspecificacionTipo[]>, assetTypeId?: number): { rules: Map<number, EspecificacionTipo>; asked: Set<number> } => {
    const own = assetTypeId == null ? [] : all[String(assetTypeId)] ?? [];
    const rules = new Map<number, EspecificacionTipo>(own.map((r) => [r.TES_Tipo_Especificacion, r]));
    const ownIds = new Set(rules.keys());
    Object.values(all).flat().forEach((r) => {
        if (ownIds.has(r.TES_Tipo_Especificacion)) return;
        const known = rules.get(r.TES_Tipo_Especificacion);
        rules.set(r.TES_Tipo_Especificacion, known ? { ...known, valores: [...new Set([...known.valores, ...r.valores])] } : r);
    });
    return { rules, asked: ownIds };
};

/** Why a number is not accepted yet, or null: only the figure (the unit is shown apart) and within its range. */
const numberProblem = (rule: EspecificacionTipo | undefined, value: string): 'not_a_number' | 'out_of_range' | null => {
    if (rule?.tipo_dato !== 'NUMBER' || value.trim() === '') return null;
    if (!/^\d+(\.\d+)?$/.test(value.trim())) return 'not_a_number';
    const n = Number(value);
    return (rule.minimo != null && n < rule.minimo) || (rule.maximo != null && n > rule.maximo) ? 'out_of_range' : null;
};

const specValue = (spec: Especificacion) => `${spec.ESP_Valor}${spec.TES_Unidad_Medida ? ` ${spec.TES_Unidad_Medida}` : ''}`;

/** The asset's specifications, grouped (hardware, system, security…), with adding and removing in place. */
export const AssetSpecsSection = ({ assetId, assetTypeId, canEdit }: { assetId: string; assetTypeId?: number; canEdit: boolean }) => {
    const { t } = useTranslation();
    const catalogTypes = useCatalogSpecTypes();
    const confirm = useConfirm();
    const { enqueueSnackbar } = useSnackbar();
    const theme = useTheme();
    const [specs, setSpecs] = useState<Especificacion[]>([]);
    const [specTypes, setSpecTypes] = useState<TipoEspecificacion[]>([]);
    const [typeSel, setTypeSel] = useState<number | ''>('');
    const [value, setValue] = useState('');
    const [saving, setSaving] = useState(false);
    const [{ rules, asked }, setRules] = useState(() => ({ rules: new Map<number, EspecificacionTipo>(), asked: new Set<number>() }));
    const sectionSurface = alpha(theme.palette.text.primary, theme.palette.mode === 'light' ? 0.035 : 0.06);
    const subtleSurface = alpha(theme.palette.text.primary, theme.palette.mode === 'light' ? 0.025 : 0.045);

    const load = useCallback(async () => {
        try {
            setSpecs(await assetService.getEspecificaciones(assetId));
        }
        catch {
            setSpecs([]);
        }
    }, [assetId]);
    useEffect(() => {
        void load();
        assetService.getTiposEspecificacion().then(setSpecTypes).catch(() => setSpecTypes([]));
    }, [load]);
    useEffect(() => {
        let alive = true;
        catalogoConfigService.especificacionesPorTipo()
            .then((all) => { if (alive) setRules(rulesFor(all, assetTypeId)); })
            .catch(() => { if (alive) setRules({ rules: new Map(), asked: new Set() }); });
        return () => { alive = false; };
    }, [assetTypeId]);

    // What the type asks for comes first, in its order; then the rest. One the asset already has is not offered again.
    const choices = useMemo(() => {
        const taken = new Set(specs.map((s) => s.TES_Tipo_Especificacion));
        const free = specTypes.filter((tp) => !taken.has(tp.TES_Tipo_Especificacion));
        const order = (id: number) => rules.get(id)?.orden ?? 0;
        return {
            asked: free.filter((tp) => asked.has(tp.TES_Tipo_Especificacion)).sort((a, b) => order(a.TES_Tipo_Especificacion) - order(b.TES_Tipo_Especificacion)),
            others: free.filter((tp) => !asked.has(tp.TES_Tipo_Especificacion)),
        };
    }, [specs, specTypes, rules, asked]);
    const rule = typeSel === '' ? undefined : rules.get(typeSel);
    const problem = numberProblem(rule, value);

    const grouped = useMemo(() => {
        const groups: Record<SpecGroupKey, Especificacion[]> = { hardware: [], system: [], security: [], network: [], source: [], other: [] };
        specs.forEach((spec) => groups[specGroup(spec.TES_Nombre)].push(spec));
        return groups;
    }, [specs]);

    const add = async () => {
        if (!typeSel || !value.trim())
            return;
        setSaving(true);
        try {
            await assetService.addEspecificacion(assetId, Number(typeSel), value.trim());
            setTypeSel('');
            setValue('');
            await load();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorDetail(err) === 'SPECIFICATION_ALREADY_EXISTS_FOR_ASSET'
                ? t('assets.specs.dup')
                : getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
        finally {
            setSaving(false);
        }
    };
    const typeOption = (tp: TipoEspecificacion) => (<MenuItem key={tp.TES_Tipo_Especificacion} value={tp.TES_Tipo_Especificacion}>
        {tp.TES_Nombre}{tp.TES_Unidad_Medida ? ` (${tp.TES_Unidad_Medida})` : ''}
      </MenuItem>);

    /** The value is written the way the server accepts it: picked from its list or catalog, yes/no, or a bare number. */
    const valueField = () => {
        const label = t('assets.specs.value');
        if (typeSel !== '' && catalogTypes.has(typeSel)) {
            return <ComponentField specificationType={typeSel} label={label} value={value} onChange={setValue} fullWidth={false}/>;
        }
        const options = rule?.tipo_dato === 'BOOLEAN' ? ['Sí', 'No'] : rule?.tipo_dato === 'LIST' ? rule.valores : [];
        if (options.length > 0) {
            return (<TextField select size="small" label={label} value={value} onChange={(e) => setValue(e.target.value)} sx={{ minWidth: 180 }}>
                {options.map((o) => <MenuItem key={o} value={o}>{rule?.tipo_dato === 'BOOLEAN' ? t(o === 'Sí' ? 'common.yes' : 'common.no') : o}</MenuItem>)}
              </TextField>);
        }
        const number = rule?.tipo_dato === 'NUMBER';
        return (<TextField size="small" label={label} value={value} onChange={(e) => setValue(e.target.value)} sx={{ minWidth: 180 }}
            onKeyDown={(e) => { if (e.key === 'Enter' && problem === null) void add(); }}
            placeholder={number ? undefined : t('assets.specs.value_placeholder')} error={problem !== null}
            helperText={problem ? t(`catalogs.models.defaults_${problem}`, { min: rule?.minimo, max: rule?.maximo }) : undefined}
            slotProps={{
                htmlInput: number ? { inputMode: 'decimal' } : undefined,
                input: number && rule?.unidad ? { endAdornment: <InputAdornment position="end">{rule.unidad}</InputAdornment> } : undefined,
            }}/>);
    };
    const remove = async (specId: number) => {
        if (!(await confirm({ message: t('common.confirm_delete'), destructive: true, confirmText: t('common.delete') }))) return;
        try {
            await assetService.deleteEspecificacion(specId);
            await load();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
    };

    const renderSection = ({ key, icon: Icon }: SpecSection) => (<Box key={key} sx={{ border: 1, borderColor: 'divider', borderRadius: 2, bgcolor: sectionSurface, overflow: 'hidden' }}>
        <Stack direction="row" spacing={1.5} alignItems="flex-start" sx={{ px: 2, py: 1.5, borderBottom: 1, borderColor: 'divider' }}>
          <Box sx={{ width: 34, height: 34, borderRadius: 1.5, display: 'grid', placeItems: 'center', bgcolor: alpha(theme.palette.primary.main, 0.12), color: 'primary.main', flex: '0 0 auto' }}>
            <Icon fontSize="small"/>
          </Box>
          <Box sx={{ minWidth: 0 }}>
            <Typography variant="subtitle2" sx={{ fontWeight: 700 }}>{t(`assets.specs.sections.${key}`)}</Typography>
            <Typography variant="caption" color="text.secondary">{t(`assets.specs.sections.${key}_hint`)}</Typography>
          </Box>
          <Chip size="small" variant="outlined" label={t('assets.specs.count', { count: grouped[key].length })} sx={{ ml: 'auto' }}/>
        </Stack>
        <Box sx={{ display: 'grid', gridTemplateColumns: { xs: '1fr', md: 'repeat(2, minmax(0, 1fr))' }, gap: 1, p: 1.5 }}>
          {grouped[key].map((spec) => (<Box key={spec.ESP_Especificacion} sx={{
                minWidth: 0, p: 1.25, border: 1, borderColor: 'divider', borderRadius: 1.5, bgcolor: subtleSurface,
                display: 'grid', gridTemplateColumns: 'minmax(0, 1fr) auto', gap: 1, alignItems: 'start',
            }}>
              <Box sx={{ minWidth: 0 }}>
                <Typography variant="caption" color="text.secondary" sx={{ fontWeight: 700 }}>{spec.TES_Nombre}</Typography>
                <Typography variant="body2" sx={{ mt: 0.25, overflowWrap: 'anywhere', wordBreak: 'break-word', lineHeight: 1.45 }}>{specValue(spec)}</Typography>
              </Box>
              {canEdit && <Tooltip title={t('common.delete') as string}>
                <IconButton size="small" color="error" onClick={() => void remove(spec.ESP_Especificacion)} aria-label={t('assets.specs.delete_item', { name: spec.TES_Nombre })}>
                  <DeleteIcon fontSize="small"/>
                </IconButton>
              </Tooltip>}
            </Box>))}
        </Box>
      </Box>);

    return (<SectionCard title={t('assets.specs.title')} icon={<MemoryIcon fontSize="small"/>}
        actions={specs.length > 0 ? <Chip size="small" variant="outlined" label={t('assets.specs.total_count', { count: specs.length })}/> : undefined}>
      {specs.length === 0
        ? <EmptyState compact title={t('assets.specs.empty')}/>
        : <Stack spacing={1.5} sx={{ mb: 2 }}>{SECTIONS.filter((s) => grouped[s.key].length > 0).map(renderSection)}</Stack>}
      {canEdit && <Stack direction="row" spacing={1.5} alignItems="center" sx={{ flexWrap: 'wrap' }}>
        <TextField select size="small" label={t('assets.specs.type')} value={typeSel} sx={{ minWidth: 220 }}
          onChange={(e) => { setTypeSel(e.target.value === '' ? '' : Number(e.target.value)); setValue(''); }}>
          {choices.asked.length > 0 && <ListSubheader>{t('assets.specs.asked')}</ListSubheader>}
          {choices.asked.map(typeOption)}
          {choices.asked.length > 0 && choices.others.length > 0 && <ListSubheader>{t('assets.specs.others')}</ListSubheader>}
          {choices.others.map(typeOption)}
        </TextField>
        {valueField()}
        <Button variant="contained" startIcon={<AddIcon />} onClick={() => void add()} disabled={!typeSel || !value.trim() || problem !== null || saving}>
          {saving ? <CircularProgress size={18}/> : t('common.add')}
        </Button>
      </Stack>}
    </SectionCard>);
};

import { Box, Chip, FormControl, InputLabel, MenuItem, Select } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { CollapsibleToolbar } from '../../components/CollapsibleToolbar';
import { SearchInput } from '../../components/SearchInput';
import type { EstadoOperativo, TipoActivo } from '../../types/inventory';
import { stateLabel } from '../../utils/catalogLabels';

interface Props {
    search: string;
    onSearch: (text: string) => void;
    type: number | 'all';
    state: number | 'all';
    types: TipoActivo[];
    states: EstadoOperativo[];
    onChange: (filters: { tipo?: number | 'all'; estado?: number | 'all' }) => void;
    activeCount: number;
}

/** Search and filters of the assets list (they live in the URL: the page passes them in). */
export const AssetsFilters = ({ search, onSearch, type, state, types, states, onChange, activeCount }: Props) => {
    const { t } = useTranslation();
    return (
        <CollapsibleToolbar
            storageKey="assets-toolbar"
            summary={activeCount ? <Chip size="small" color="primary" variant="outlined" label={t('common.active_filters_count', { count: activeCount })} /> : undefined}
            search={<SearchInput value={search} onChange={onSearch} placeholder={t('assets.search_placeholder')} />}
        >
            <Box sx={{ display: 'flex', gap: 1.5, flexWrap: 'wrap', alignItems: 'center' }}>
                <FormControl size="small" sx={{ minWidth: { xs: '100%', sm: 200 } }}>
                    <InputLabel id="filtro-tipo-etiqueta">{t('assets.filter_type')}</InputLabel>
                    <Select labelId="filtro-tipo-etiqueta" label={t('assets.filter_type')} value={types.length ? type : 'all'}
                        name="filtro-tipo" inputProps={{ 'aria-label': t('assets.filter_type') }}
                        onChange={(e) => onChange({ tipo: e.target.value as number | 'all' })}>
                        <MenuItem value="all">{t('assets.all_types')}</MenuItem>
                        {types.map((tp) => <MenuItem key={tp.TAC_Tipo_Activo} value={tp.TAC_Tipo_Activo}>{tp.TAC_Nombre}</MenuItem>)}
                    </Select>
                </FormControl>
                <FormControl size="small" sx={{ minWidth: { xs: '100%', sm: 200 } }}>
                    <InputLabel id="filtro-estado-etiqueta">{t('assets.filter_state')}</InputLabel>
                    <Select labelId="filtro-estado-etiqueta" label={t('assets.filter_state')} value={states.length ? state : 'all'}
                        name="filtro-estado" inputProps={{ 'aria-label': t('assets.filter_state') }}
                        onChange={(e) => onChange({ estado: e.target.value as number | 'all' })}>
                        <MenuItem value="all">{t('assets.all_states')}</MenuItem>
                        {states.map((e) => <MenuItem key={e.EOP_Estado_Operativo} value={e.EOP_Estado_Operativo}>{stateLabel(t, e.EOP_Nombre)}</MenuItem>)}
                    </Select>
                </FormControl>
            </Box>
        </CollapsibleToolbar>
    );
};

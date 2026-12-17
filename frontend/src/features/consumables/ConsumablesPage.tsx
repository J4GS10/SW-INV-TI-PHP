import { useCallback, useEffect, useState } from 'react';
import { Box, TableCell, TableRow, Button, IconButton, Chip, Tooltip, FormControlLabel, Switch, } from '@mui/material';
import { PageHeader, DataTableShell } from '../../components/ui';
import AddIcon from '@mui/icons-material/Add';
import EditIcon from '@mui/icons-material/Edit';
import DeleteIcon from '@mui/icons-material/Delete';
import ArrowDownwardIcon from '@mui/icons-material/ArrowDownward';
import ArrowUpwardIcon from '@mui/icons-material/ArrowUpward';
import WarningAmberIcon from '@mui/icons-material/WarningAmber';
import HistoryIcon from '@mui/icons-material/History';
import TuneIcon from '@mui/icons-material/Tune';
import { formatMoney } from '../../utils/currency';
import { useSearchParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { emptyStateProps } from '../../utils/emptyState';
import { useSnackbar } from 'notistack';
import { SearchInput } from '../../components/SearchInput';
import { consumableService } from './consumableService';
import { Consumible } from '../../types/consumables';
import { ConsumableDialog } from './ConsumableDialog';
import { ConsumableThresholdsDialog } from './ConsumableThresholdsDialog';
import NotificationsActiveOutlinedIcon from '@mui/icons-material/NotificationsActiveOutlined';
import { StockDialog, type StockModo } from './StockDialog';
import { ConsumableHistoryDialog } from './ConsumableHistoryDialog';
import { downloadCsv } from '../../api/downloadCsv';
import { getApiErrorDetail } from '../../api/errors';
import { ExportMenuButton } from '../../components/ExportMenuButton';
import { usePermissions } from '../../hooks/usePermissions';
import { CollapsibleToolbar } from '../../components/CollapsibleToolbar';
import { useConfirm } from '../../components/confirm-context';
import { useSedes } from '../../hooks/useSedes';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { quantityWithUnit } from '../../utils/catalogLabels';
export const ConsumablesPage = () => {
    const { t, i18n } = useTranslation();
    const { canOperate, canAdminInventory, canManageConsumables, canExportLists: canExport, canSeeCosts, canSetThresholds } = usePermissions();
    // El técnico fija mínimos y avisos de sus sedes; TI lo hace en la edición completa.
    const [thresholdTarget, setThresholdTarget] = useState<Consumible | null>(null);
    const { sedes } = useSedes();
    const siteName = (id?: number | null) => sedes.find((s) => s.SED_Sede === id)?.SED_Nombre ?? '—';
    const confirm = useConfirm();
    const { enqueueSnackbar } = useSnackbar();
    const [items, setItems] = useState<Consumible[]>([]);
    const [loading, setLoading] = useState(true);
    // En la dirección: «Stock bajo» de los pendientes llega a la lista ya filtrada.
    const [params, setParams] = useSearchParams();
    const setParam = useCallback((clave: string, valor: string) => setParams((prev) => {
        const next = new URLSearchParams(prev);
        if (valor) next.set(clave, valor); else next.delete(clave);
        return next;
    }, { replace: true }), [setParams]);
    const search = params.get('q') ?? '';
    const setSearch = useCallback((v: string) => setParam('q', v), [setParam]);
    const soloBajo = params.get('bajo') === '1';
    const [dialogOpen, setDialogOpen] = useState(false);
    const [toEdit, setToEdit] = useState<Consumible | null>(null);
    const [stockModo, setStockModo] = useState<StockModo | null>(null);
    const [stockTarget, setStockTarget] = useState<Consumible | null>(null);
    const [histTarget, setHistTarget] = useState<Consumible | null>(null);
    const latestLoad = useLatestRequest();
    const load = useCallback(async () => {
        const isLatest = latestLoad();
        setLoading(true);
        try {
            const data = await consumableService.list(soloBajo);
            // Una respuesta que llega tarde (recarga en vivo, filtro cambiado) no pisa la más reciente.
            if (!isLatest()) return;
            setItems(data);
        }
        catch {
            enqueueSnackbar(t('common.error_loading'), { variant: 'error' });
        }
        finally {
            if (isLatest()) setLoading(false);
        }
    }, [latestLoad, enqueueSnackbar, soloBajo, t]);
    useEffect(() => { load(); }, [load]);
    useLiveRefresh(load, { resources: [...LIVE.consumibles] });
    const handleDelete = async (c: Consumible) => {
        if (!(await confirm({ message: t('common.confirm_delete'), destructive: true, confirmText: t('common.delete') })))
            return;
        try {
            await consumableService.remove(c.CON_Consumible);
            load();
        }
        catch (err: unknown) {
            const code = getApiErrorDetail(err);
            enqueueSnackbar(code === 'CANNOT_DELETE_CONSUMABLE_HAS_MOVEMENTS'
                ? t('consumables.error_has_movements')
                : t('common.error_generic'), { variant: 'error' });
        }
    };
    const filtered = items.filter((c) => c.CON_Nombre.toLowerCase().includes(search.toLowerCase()) ||
        (c.CON_Categoria ?? '').toLowerCase().includes(search.toLowerCase()));
    return (<Box>
      <PageHeader
        title={t('consumables.title')}
        help="consumables"
        badge={filtered.length}
        actions={<>
          {canExport && <ExportMenuButton onExport={(lang) => downloadCsv(`/export/consumibles.csv?${new URLSearchParams(Object.entries({ q: search.trim(), solo_bajo: soloBajo ? 'true' : '' }).filter(([, v]) => v !== '')).toString()}`, 'consumibles.csv', lang)}/>}
          {canManageConsumables && (<Button variant="contained" startIcon={<AddIcon />} onClick={() => { setToEdit(null); setDialogOpen(true); }}>
            {t('consumables.new_btn')}
          </Button>)}
        </>}
      />

      <CollapsibleToolbar
        storageKey="consumables"
        search={<SearchInput value={search} onChange={setSearch}/>}
        summary={soloBajo && <Chip size="small" color="warning" variant="outlined" label={t('consumables.only_low')}/>}
      >
        <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 1.5, alignItems: 'center' }}>
          <FormControlLabel control={<Switch checked={soloBajo} onChange={(e) => setParam('bajo', e.target.checked ? '1' : '')} color="warning"/>} label={t('consumables.only_low')} sx={{ color: 'text.secondary' }}/>
        </Box>
      </CollapsibleToolbar>

      <ConsumableDialog open={dialogOpen} toEdit={toEdit} onClose={(r) => { setDialogOpen(false); setToEdit(null); if (r)
        load(); }}/>
      <StockDialog open={!!stockModo} modo={stockModo ?? 'entrada'} consumible={stockTarget} onClose={(r) => {
            setStockModo(null);
            setStockTarget(null);
            if (r)
                load();
        }}/>
      <ConsumableHistoryDialog open={!!histTarget} consumible={histTarget} onClose={() => setHistTarget(null)}/>
      <ConsumableThresholdsDialog consumable={thresholdTarget} onClose={(r) => { setThresholdTarget(null); if (r) load(); }}/>

      <DataTableShell
        columns={[
          { key: 'name', label: t('consumables.field_name'), sortValue: (c: Consumible) => c.CON_Nombre },
          { key: 'category', label: t('consumables.field_category'), sortValue: (c: Consumible) => c.CON_Categoria },
          { key: 'site', label: t('scope.sede'), sortValue: (c: Consumible) => siteName(c.SED_Sede) },
          { key: 'stock', label: t('consumables.stock'), sortValue: (c: Consumible) => c.CON_Stock_Actual },
          { key: 'min', label: t('consumables.field_min'), sortValue: (c: Consumible) => c.minimo_efectivo ?? c.CON_Stock_Minimo },
          ...(canSeeCosts ? [{ key: 'cost', label: t('consumables.avg_cost'), align: 'right' as const, sortValue: (c: Consumible) => c.CON_Costo_Unitario }] : []),
          { key: 'actions', label: t('common.actions'), align: 'right' },
        ]}
        rows={filtered}
        loading={loading}
        {...emptyStateProps(t, 'consumables', { buscando: !!search.trim(), onLimpiar: () => setSearch(''), onCrear: canManageConsumables ? () => { setToEdit(null); setDialogOpen(true); } : undefined })}
        renderRow={(c) => (<TableRow key={c.CON_Consumible} sx={{ '&:hover': { bgcolor: 'action.hover' } }}>
            <TableCell sx={{ color: 'text.primary', fontWeight: 'bold' }}>{c.CON_Nombre}</TableCell>
            <TableCell sx={{ color: 'text.secondary' }}>{c.CON_Categoria ?? '—'}</TableCell>
            <TableCell sx={{ color: 'text.secondary' }}>{siteName(c.SED_Sede)}</TableCell>
            <TableCell>
              <Chip icon={c.bajo_stock ? <WarningAmberIcon /> : undefined} label={quantityWithUnit(t, c.CON_Stock_Actual, c.CON_Unidad)} size="small" color={c.bajo_stock ? 'warning' : 'primary'} variant={c.bajo_stock ? 'filled' : 'outlined'}/>
            </TableCell>
            <TableCell sx={{ color: 'text.secondary' }}>{c.minimo_efectivo ?? c.CON_Stock_Minimo}</TableCell>
            {canSeeCosts && <TableCell align="right" sx={{ color: 'text.secondary' }}>{c.CON_Costo_Unitario != null ? formatMoney(c.CON_Costo_Unitario, c.CON_Moneda ?? 'GTQ', i18n.language) : '—'}</TableCell>}
            <TableCell align="right" sx={{ '@media (pointer: coarse)': { whiteSpace: 'normal' } }}>
              {canOperate && (<>
              <Tooltip title={t('consumables.entry_title') as string}>
                <IconButton aria-label={`${t('consumables.entry_title')}: ${c.CON_Nombre}`} size="small" sx={{ color: 'success.main' }} onClick={() => { setStockTarget(c); setStockModo('entrada'); }}>
                  <ArrowUpwardIcon fontSize="small"/>
                </IconButton>
              </Tooltip>
              <Tooltip title={t('consumables.exit_title') as string}>
                <IconButton aria-label={`${t('consumables.exit_title')}: ${c.CON_Nombre}`} size="small" sx={{ color: 'warning.main' }} onClick={() => { setStockTarget(c); setStockModo('salida'); }}>
                  <ArrowDownwardIcon fontSize="small"/>
                </IconButton>
              </Tooltip>
              </>)}
              {canSetThresholds && !canManageConsumables && (
              <Tooltip title={t('consumables.thresholds_btn')}>
                <IconButton size="small" sx={{ color: 'info.main' }} aria-label={`${t('consumables.thresholds_btn')}: ${c.CON_Nombre}`} onClick={() => setThresholdTarget(c)}>
                  <NotificationsActiveOutlinedIcon fontSize="small"/>
                </IconButton>
              </Tooltip>)}
              <Tooltip title={t('consumables.history') as string}>
                <IconButton aria-label={`${t('consumables.history')}: ${c.CON_Nombre}`} size="small" sx={{ color: 'text.secondary' }} onClick={() => setHistTarget(c)}>
                  <HistoryIcon fontSize="small"/>
                </IconButton>
              </Tooltip>
              {canAdminInventory && (<>
              <Tooltip title={t('consumables.adjust_title')}>
                <IconButton aria-label={`${t('consumables.adjust_title')}: ${c.CON_Nombre}`} size="small" sx={{ color: 'info.main' }} onClick={() => { setStockTarget(c); setStockModo('ajuste'); }}>
                  <TuneIcon fontSize="small"/>
                </IconButton>
              </Tooltip>
              </>)}
              {canManageConsumables && (<Tooltip title={t('common.edit')}>
                <IconButton aria-label={`${t('common.edit')}: ${c.CON_Nombre}`} size="small" sx={{ color: 'primary.main' }} onClick={() => { setToEdit(c); setDialogOpen(true); }}>
                  <EditIcon fontSize="small"/>
                </IconButton>
              </Tooltip>)}
              {canAdminInventory && (<>
              <Tooltip title={t('common.delete')}>
                <IconButton aria-label={`${t('common.delete')}: ${c.CON_Nombre}`} size="small" sx={{ color: 'error.main' }} onClick={() => handleDelete(c)}>
                  <DeleteIcon fontSize="small"/>
                </IconButton>
              </Tooltip>
              </>)}
            </TableCell>
          </TableRow>)}
      />
    </Box>);
};

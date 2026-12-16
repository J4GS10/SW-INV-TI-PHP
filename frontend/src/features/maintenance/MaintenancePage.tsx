import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Box, TableCell, TableRow, Button, Chip, IconButton, Tooltip, FormControl, InputLabel, MenuItem, Select } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import { PageHeader, DataTableShell } from '../../components/ui';
import VisibilityIcon from '@mui/icons-material/Visibility';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import { useTranslation } from 'react-i18next';
import { formatDate } from '../../utils/dates';
import { emptyStateProps } from '../../utils/emptyState';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { maintenanceService } from './maintenanceService';
import { Mantenimiento } from '../../types/maintenance';
import { MaintenanceDialog } from './MaintenanceDialog';
import { MaintenanceDetailDialog } from './MaintenanceDetailDialog';
import { useConfirm } from '../../components/confirm-context';
import { ExportMenuButton } from '../../components/ExportMenuButton';
import { downloadCsv } from '../../api/downloadCsv';
import { usePermissions } from '../../hooks/usePermissions';
import { formatMoney } from '../../utils/currency';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { useServerPaging } from '../../hooks/useServerPaging';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { CollapsibleToolbar } from '../../components/CollapsibleToolbar';
import { SearchInput } from '../../components/SearchInput';
import { rowLink } from '../../components/ui/rowLink';
import { useLatestRequest } from '../../hooks/useLatestRequest';
export const MaintenancePage = () => {
    const { t, i18n } = useTranslation();
    const { canOperate, canAdminInventory, canExport, canSeeCosts } = usePermissions();
    const confirm = useConfirm();
    const { enqueueSnackbar } = useSnackbar();
    const [tickets, setTickets] = useState<Mantenimiento[]>([]);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);
    // Los filtros viven en la dirección: un pendiente, un enlace o «atrás» llegan a la misma lista.
    const [searchParams, setSearchParams] = useSearchParams();
    const setParam = useCallback((clave: string, valor: string) => setSearchParams((prev) => {
        const next = new URLSearchParams(prev);
        if (valor) next.set(clave, valor); else next.delete(clave);
        return next;
    }, { replace: true }), [setSearchParams]);
    const texto = searchParams.get('q') ?? '';
    const setTexto = useCallback((v: string) => setParam('q', v), [setParam]);
    const estado = (['abierto', 'cerrado'].find((e) => e === searchParams.get('estado')) ?? '') as '' | 'abierto' | 'cerrado';
    const busqueda = useDebouncedValue(texto.trim());
    const { pedido, tabla } = useServerPaging(`${busqueda}|${estado}`);
    // ?nuevo=<activo>: llega desde la ficha del activo o una devolución con daño.
    const activoNuevo = searchParams.get('nuevo');
    // ?crear=1: abre el formulario vacío (acciones rápidas).
    const createOpen = !!activoNuevo || !!searchParams.get('crear');
    const setCreateOpen = useCallback((abrir: boolean) => setSearchParams((prev) => {
        const next = new URLSearchParams(prev);
        if (abrir) next.set('crear', '1'); else { next.delete('crear'); next.delete('nuevo'); }
        return next;
    }, { replace: true }), [setSearchParams]);
    const ver = searchParams.get('ver');
    const [selected, setSelected] = useState<Mantenimiento | null>(null);
    const latestLoadData = useLatestRequest();
    const loadData = useCallback(() => {
        const isLatest = latestLoadData();
        setLoading(true);
        maintenanceService.list({ ...pedido, q: busqueda || undefined, estado: estado || undefined })
            .then((pagina) => { if (isLatest()) { setTickets(pagina.items); setTotal(pagina.total); } })
            .catch(() => { if (isLatest()) enqueueSnackbar(t('common.error_loading'), { variant: 'error' }); })
            .finally(() => { if (isLatest()) setLoading(false); });
    }, [latestLoadData, pedido, busqueda, estado, enqueueSnackbar, t]);
    useLiveRefresh(loadData, { resources: [...LIVE.equipos, ...LIVE.catalogos] });
    useEffect(() => { void Promise.resolve().then(loadData); }, [loadData]);
    // ?ver=<ticket>: llega desde un pendiente, directo al caso.
    useEffect(() => {
        if (!ver) return undefined;
        let vivo = true;
        maintenanceService.getById(ver)
            .then((ticket) => { if (vivo) setSelected(ticket); })
            .catch((err: unknown) => { if (vivo) enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' }); })
            .finally(() => { if (vivo) setParam('ver', ''); });
        return () => { vivo = false; };
    }, [ver, setParam, enqueueSnackbar, t]);
    const handleDelete = async (row: Mantenimiento) => {
        if (!row.MAN_Fecha_Cierre) {
            enqueueSnackbar(t('maintenance.cant_delete_open'), {
                variant: 'warning',
            });
            return;
        }
        if (!(await confirm({ message: t('common.confirm_delete'), destructive: true, confirmText: t('common.delete') })))
            return;
        try {
            await maintenanceService.remove(row.MAN_Mantenimiento);
            enqueueSnackbar(t('common.success_update'), { variant: 'success' });
            loadData();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
        }
    };
    return (<Box>
      <PageHeader help="maintenance"
        title={t('maintenance.title')}
        badge={total}
        actions={canExport || canOperate ? <>{canExport && <ExportMenuButton onExport={(lang) => downloadCsv('/export/mantenimientos.csv', 'mantenimientos.csv', lang)}/>}{canOperate && <Button variant="contained" startIcon={<AddIcon />} onClick={() => setCreateOpen(true)}>{t('maintenance.new_ticket')}</Button>}</> : undefined}
      />

      <MaintenanceDialog open={createOpen && canOperate} activoInicialId={activoNuevo} onClose={(refresh) => { setCreateOpen(false); if (refresh)
        loadData(); }}/>
      <MaintenanceDetailDialog open={!!selected} ticket={selected} onClose={() => setSelected(null)} onChanged={loadData}/>

      <CollapsibleToolbar storageKey="maintenance-toolbar" search={<SearchInput value={texto} onChange={setTexto}/>}>
        <FormControl size="small" sx={{ minWidth: { xs: '100%', sm: 180 } }}>
          <InputLabel id="man-filtro-estado">{t('operations.table.status')}</InputLabel>
          <Select labelId="man-filtro-estado" label={t('operations.table.status')} value={estado} onChange={(e) => setParam('estado', e.target.value)}>
            <MenuItem value="">{t('common.all')}</MenuItem>
            <MenuItem value="abierto">{t('maintenance.open')}</MenuItem>
            <MenuItem value="cerrado">{t('common.closed')}</MenuItem>
          </Select>
        </FormControl>
      </CollapsibleToolbar>

      <DataTableShell
        columns={[
          { key: 'date', label: t('maintenance.col_date'), serverSortable: true },
          { key: 'asset', label: t('maintenance.col_asset'), serverSortable: true },
          { key: 'type', label: t('maintenance.col_type'), serverSortable: true },
          { key: 'failure', label: t('maintenance.col_failure') },
          ...(canSeeCosts ? [{ key: 'cost', label: t('maintenance.col_cost'), serverSortable: true }] : []),
          { key: 'status', label: t('operations.table.status'), serverSortable: true },
          { key: 'actions', label: t('common.actions'), align: 'right' },
        ]}
        rows={tickets}
        loading={loading}
        total={total}
        {...tabla}
        {...emptyStateProps(t, 'maintenance', { buscando: !!busqueda || !!estado, onCrear: canOperate ? () => setCreateOpen(true) : undefined })}
        renderRow={(row) => {
            const cerrado = !!row.MAN_Fecha_Cierre;
            return (<TableRow key={row.MAN_Mantenimiento} hover sx={{ cursor: 'pointer' }} {...rowLink(() => setSelected(row))}>
                <TableCell>{formatDate(row.MAN_Fecha_Ingreso, i18n.language)}</TableCell>
                <TableCell sx={{ fontWeight: 'bold' }}>{row.activo?.ACT_Codigo_Interno ?? '—'}</TableCell>
                <TableCell>{row.tipo_mantenimiento?.TMA_Nombre ?? '—'}</TableCell>
                <TableCell sx={{ maxWidth: 280, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>
                  {row.MAN_Descripcion_Falla}
                </TableCell>
                {canSeeCosts && <TableCell sx={{ whiteSpace: 'nowrap' }}>{formatMoney(row.MAN_Costo_Total, row.MAN_Moneda, i18n.language)}</TableCell>}
                <TableCell>
                  <Chip label={cerrado ? t('common.closed') : t('maintenance.open')} color={cerrado ? 'default' : 'warning'} size="small"/>
                </TableCell>
                <TableCell align="right" onClick={(e) => e.stopPropagation()} onKeyDown={(e) => e.stopPropagation()}>
                  <Tooltip title={t('common.view') as string}>
                    <IconButton aria-label={`${t('common.view')}: ${row.activo?.ACT_Codigo_Interno ?? row.MAN_Descripcion_Falla}`} size="small" onClick={() => setSelected(row)}>
                      <VisibilityIcon fontSize="small"/>
                    </IconButton>
                  </Tooltip>
                  {cerrado && canAdminInventory && (<Tooltip title={t('common.delete') as string}>
                      <IconButton aria-label={`${t('common.delete')}: ${row.activo?.ACT_Codigo_Interno ?? row.MAN_Descripcion_Falla}`} size="small" color="error" onClick={() => handleDelete(row)}>
                        <DeleteIcon fontSize="small"/>
                      </IconButton>
                    </Tooltip>)}
                </TableCell>
              </TableRow>);
        }}
      />
    </Box>);
};

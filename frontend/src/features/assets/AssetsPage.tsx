import { useCallback, useEffect, useMemo, useState } from 'react';
import {
    Box, TableCell, TableRow, IconButton, Button, Tooltip, Checkbox,
} from '@mui/material';
import { useLocation, useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { PageHeader, StatusChip, DataTableShell } from '../../components/ui';
import EditIcon from '@mui/icons-material/Edit';
import VisibilityIcon from '@mui/icons-material/Visibility';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import AddIcon from '@mui/icons-material/Add';
import QrCodeScannerIcon from '@mui/icons-material/QrCodeScanner';
import AssignmentIndIcon from '@mui/icons-material/AssignmentInd';
import AssignmentReturnIcon from '@mui/icons-material/AssignmentReturn';
import { useTranslation } from 'react-i18next';
import { stateLabel, stateVariant, catalogSlug } from '../../utils/catalogLabels';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { downloadCsv } from '../../api/downloadCsv';
import { AssetDialog } from './AssetDialog';
import { BajaDialog } from './BajaDialog';
import { AssetDetailDialog } from './AssetDetailDialog';
import { assetService } from './assetService';
import { catalogService } from '../catalogs/catalogService';
import { Activo, EstadoOperativo, Marca, Modelo, TipoActivo } from '../../types/inventory';
import { ExportMenuButton } from '../../components/ExportMenuButton';
import { SavedViewsMenu } from '../../components/SavedViewsMenu';
import PlaceIcon from '@mui/icons-material/Place';
import { InstalacionAreaDialog } from '../operations/InstalacionAreaDialog';
import { reglasDe } from '../../utils/clasesActivo';
import { usePermissions } from '../../hooks/usePermissions';
import { normalizeLanguage } from '../../types/language';
import { useAccionPagina, useWorkspace } from '../../context/workspace-context';
import { RowActionsMenu, type RowAction } from '../../components/RowActionsMenu';
import { accionesDisponibles, type AccionActivo } from '../../utils/acciones';
import { serialLabel } from '../../utils/assetDisplay';
import type { SortState } from '../../components/ui/tableSort';
import { BatchEditDialog } from './BatchEditDialog';
import { AssetsBulkToolbar } from './AssetsBulkToolbar';
import { AssetsFilters } from './AssetsFilters';
import { TableSettingsMenu } from '../../components/TableSettingsMenu';
import { useTableConfig } from '../../hooks/useTableConfig';
import { useAuth } from '../../context/auth-context';
import { useMediaQuery, type Theme } from '@mui/material';
import BuildIcon from '@mui/icons-material/Build';
import HistoryIcon from '@mui/icons-material/History';
import SwapHorizIcon from '@mui/icons-material/SwapHoriz';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { LIVE } from '../../hooks/liveResources';
import { useFilePreview } from '../../components/file-preview/file-preview-context';
import { useLatestRequest } from '../../hooks/useLatestRequest';

/** Parámetros de la URL que forman una vista (la página no cuenta). */
const CLAVES_VISTA = ['q', 'tipo', 'estado'];

export const AssetsPage = () => {
    const { t, i18n } = useTranslation();
    const { canOperate, canAdminInventory, canRegisterAssets, canExportLists: canExport } = usePermissions();
    // Seleccionar solo sirve para las acciones en lote: un rol sin ninguna (p. ej. Solo consulta) no ve las casillas.
    const seleccionable = canOperate || canAdminInventory || canExport;
    const { enqueueSnackbar } = useSnackbar();
    const { showBlob } = useFilePreview();
    const { abrirEntrega, abrirDevolucion, agregarReciente } = useWorkspace();
    const navigate = useNavigate();
    const location = useLocation();
    const { codigo } = useParams<{ codigo?: string }>();
    const [params, setParams] = useSearchParams();

    // ── Catálogos (para dropdowns) ──────────────────────────────────────────
    const [marcas, setMarcas] = useState<Marca[]>([]);
    const [modelos, setModelos] = useState<Modelo[]>([]);
    const [tipos, setTipos] = useState<TipoActivo[]>([]);
    const [estados, setEstados] = useState<EstadoOperativo[]>([]);

    // ── Datos de la página actual (server-side) ─────────────────────────────
    const [activos, setActivos] = useState<Activo[]>([]);
    const [total, setTotal] = useState(0);
    const [loading, setLoading] = useState(true);

    // ── Filtros y paginación: viven en la URL (se comparten y sobreviven a la navegación) ──
    const q = params.get('q') ?? '';
    const tipoFilter: number | 'all' = params.get('tipo') ? Number(params.get('tipo')) : 'all';
    const estadoFilter: number | 'all' = params.get('estado') ? Number(params.get('estado')) : 'all';
    const page = Math.max(0, Number(params.get('p') ?? 0) || 0);
    const rowsPerPage = Number(params.get('n') ?? 25) || 25;
    const [searchTerm, setSearchTerm] = useState(q);

    const setFiltros = useCallback((cambios: Record<string, string | number | null>, reiniciarPagina = true) => {
        setParams((prev) => {
            const next = new URLSearchParams(prev);
            Object.entries(cambios).forEach(([k, v]) => {
                if (v === null || v === '' || v === 'all') next.delete(k);
                else next.set(k, String(v));
            });
            if (reiniciarPagina) next.delete('p');
            return next;
        }, { replace: true });
    }, [setParams]);

    const consultaVista = useMemo(() => {
        const v = new URLSearchParams();
        CLAVES_VISTA.forEach((k) => { const val = params.get(k); if (val) v.set(k, val); });
        return v.toString();
    }, [params]);

    // Texto: debounce hacia la URL, y sincronía si la URL cambia (vista aplicada, atrás/adelante).
    useEffect(() => { setSearchTerm(q); }, [q]);
    useEffect(() => {
        if (searchTerm === q) return undefined;
        const timer = setTimeout(() => setFiltros({ q: searchTerm.trim() || null }), 400);
        return () => clearTimeout(timer);
    }, [searchTerm, q, setFiltros]);

    // ── Selección (persiste entre páginas) ──────────────────────────────────
    const [seleccion, setSeleccion] = useState<Map<string, Activo>>(new Map());
    const [bajaLote, setBajaLote] = useState<Activo[] | null>(null);
    const [edicionLote, setEdicionLote] = useState<Activo[] | null>(null);
    // Columnas visibles y densidad: preferencia del usuario en esta página.
    const { user } = useAuth();
    const tabla = useTableConfig('activos', user?.sub);
    const [orden, setOrden] = useState<SortState | null>(null);
    const verCustodio = !!user && ['ADMIN_TI', 'TECNICO', 'AUDITOR'].includes(user.role);
    // En un celular se dejan código, quién lo tiene, estado y acciones: lo demás está en la ficha.
    const esMovil = useMediaQuery((th: Theme) => th.breakpoints.down('sm'));
    const columnasOcultas = useMemo(() => (esMovil ? new Set([...tabla.ocultas, 'select', 'type', 'brand', 'model', 'serial', 'host']) : tabla.ocultas), [esMovil, tabla.ocultas]);
    const columnasConfigurables = [
        { key: 'type', label: t('assets.table.type') }, { key: 'brand', label: t('assets.dialog.brand') },
        { key: 'model', label: t('assets.dialog.model') }, { key: 'serial', label: t('assets.table.serial') },
        { key: 'host', label: t('assets.table.host') }, { key: 'status', label: t('assets.table.status') },
    ];

    // ── Diálogos ────────────────────────────────────────────────────────────
    const [editOpen, setEditOpen] = useState(false);
    const [detailOpen, setDetailOpen] = useState(false);
    const [selected, setSelected] = useState<Activo | null>(null);
    const [bajaTarget, setBajaTarget] = useState<Activo | null>(null);
    const [instalacion, setInstalacion] = useState<{ modo: 'instalar' | 'retirar'; activo: Activo } | null>(null);

    // ── Cargar catálogos (en caché: navegar de vuelta es inmediato) ─────────
    useEffect(() => {
        let incompleto = false;
        const vacio = <T,>(): T[] => { incompleto = true; return []; };
        Promise.all([
            assetService.getMarcas().catch(() => vacio<Marca>()),
            assetService.getTipos().catch(() => vacio<TipoActivo>()),
            assetService.getEstados().catch(() => vacio<EstadoOperativo>()),
            catalogService.getModelosFlat().catch(() => vacio<Modelo>()),
        ]).then(([marcasData, tiposData, estadosData, modelosFlat]) => {
            setMarcas(marcasData);
            setTipos(tiposData);
            setEstados(estadosData);
            setModelos(modelosFlat);
            // Sin catálogos los filtros quedan vacíos: se avisa en lugar de mostrar listas vacías sin explicación.
            if (incompleto) enqueueSnackbar(t('common.error_loading'), { variant: 'warning' });
        });
    }, [enqueueSnackbar, t]);

    // ── Cargar página de activos (server-side) ──────────────────────────────
    const latestLoadActivos = useLatestRequest();
    const loadActivos = useCallback(async () => {
        const isLatest = latestLoadActivos();
        setLoading(true);
        try {
            const result = await assetService.searchActivos({
                q: q.trim() || undefined,
                tipo_activo_id: tipoFilter !== 'all' ? tipoFilter : undefined,
                estado_operativo_id: estadoFilter !== 'all' ? estadoFilter : undefined,
                page: page + 1,
                per_page: rowsPerPage,
                sort: orden?.key,
                sort_dir: orden?.direction,
            });
            if (!isLatest()) return;
            setActivos(result.items);
            setTotal(result.total);
        } catch {
            enqueueSnackbar(t('common.error_loading'), { variant: 'error' });
        } finally {
            if (isLatest()) setLoading(false);
        }
    }, [latestLoadActivos, q, tipoFilter, estadoFilter, page, rowsPerPage, orden, enqueueSnackbar, t]);

    useEffect(() => { loadActivos(); }, [loadActivos]);
    useLiveRefresh(loadActivos, { resources: [...LIVE.equipos, ...LIVE.personas, ...LIVE.catalogos] });

    // ── Ficha con dirección propia: /activos/LAP-00001 ──────────────────────
    useEffect(() => {
        if (!codigo) { setDetailOpen(false); return undefined; }
        let vivo = true;
        assetService.getActivoByCode(codigo).then((a) => {
            if (!vivo) return;
            setSelected(a);
            setDetailOpen(true);
            agregarReciente({ tipo: 'activo', id: a.ACT_Activo, titulo: a.ACT_Codigo_Interno, subtitulo: a.ACT_Serie_Fabricante ?? undefined, ruta: `/activos/${encodeURIComponent(a.ACT_Codigo_Interno)}` });
        }).catch(() => {
            if (!vivo) return;
            enqueueSnackbar(t('scanner.not_found'), { variant: 'warning' });
            navigate({ pathname: '/activos', search: location.search }, { replace: true });
        });
        return () => { vivo = false; };
        // location.search solo se usa para volver; no debe recargar la ficha.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [codigo, agregarReciente, enqueueSnackbar, navigate, t]);

    // La ficha abierta muestra el equipo guardado en `selected`: si otra persona lo cambia,
    // se vuelve a leer (la lista se recarga aparte). No mientras se edita, para no pisar el formulario.
    const selectedId = selected?.ACT_Activo;
    const reloadSelected = useCallback(async () => {
        if (!selectedId) return;
        try {
            const fresh = await assetService.getActivo(selectedId);
            setSelected((current) => (current?.ACT_Activo === fresh.ACT_Activo ? fresh : current));
        } catch {
            // Dado de baja o fuera de su alcance: la ficha queda como estaba.
        }
    }, [selectedId]);
    useLiveRefresh(reloadSelected, { resources: [...LIVE.equipos, ...LIVE.personas, ...LIVE.catalogos], enabled: detailOpen && !editOpen });

    // «?nuevo=1» (paleta de comandos o atajo) abre el alta.
    useEffect(() => {
        if (params.get('nuevo') && canRegisterAssets) {
            setSelected(null);
            setEditOpen(true);
            setFiltros({ nuevo: null }, false);
        }
    }, [params, canRegisterAssets, setFiltros]);

    const handleNew = useCallback(() => { setSelected(null); setEditOpen(true); }, []);
    useAccionPagina('nuevo', canRegisterAssets ? handleNew : null);

    // ── Métricas de filtros activos ─────────────────────────────────────────
    const activeFilters = [q.trim(), estadoFilter !== 'all', tipoFilter !== 'all'].filter(Boolean).length;

    // ── Selección ───────────────────────────────────────────────────────────
    const selectedCount = seleccion.size;
    const selectedVisibleCount = activos.filter((a) => seleccion.has(a.ACT_Activo)).length;
    const allVisibleSelected = activos.length > 0 && selectedVisibleCount === activos.length;
    const someVisibleSelected = selectedVisibleCount > 0 && selectedVisibleCount < activos.length;
    const handleToggleVisibleSelection = () => {
        setSeleccion((prev) => {
            const next = new Map(prev);
            if (allVisibleSelected) activos.forEach((a) => next.delete(a.ACT_Activo));
            else activos.forEach((a) => next.set(a.ACT_Activo, a));
            return next;
        });
    };
    const handleToggleAssetSelection = (asset: Activo) => {
        setSeleccion((prev) => {
            const next = new Map(prev);
            if (next.has(asset.ACT_Activo)) next.delete(asset.ACT_Activo); else next.set(asset.ACT_Activo, asset);
            return next;
        });
    };
    const limpiarSeleccion = () => setSeleccion(new Map());
    const tras = () => { limpiarSeleccion(); loadActivos(); };

    // ── Resolución de nombres desde catálogos ───────────────────────────────
    const getTipoName = (id: number) => tipos.find((tp) => tp.TAC_Tipo_Activo === id)?.TAC_Nombre ?? '—';
    const getEstadoInfo = (id: number) => estados.find((e) => e.EOP_Estado_Operativo === id);
    const getModelo = (id: number) => modelos.find((m) => m.MOD_Modelo === id);
    const getMarcaName = (modeloId: number) => {
        const mod = getModelo(modeloId);
        if (!mod) return '—';
        return marcas.find((m) => m.MAR_Marca === mod.MAR_Marca)?.MAR_Nombre ?? '—';
    };
    const getModeloName = (id: number) => getModelo(id)?.MOD_Nombre ?? '—';

    // ── Handlers ────────────────────────────────────────────────────────────
    const handleEdit = (asset: Activo) => { setSelected(asset); setEditOpen(true); };
    const handleView = (asset: Activo) => navigate({ pathname: `/activos/${encodeURIComponent(asset.ACT_Codigo_Interno)}`, search: location.search });
    const cerrarFicha = () => { setDetailOpen(false); setSelected(null); navigate({ pathname: '/activos', search: location.search }); };

    const etiquetaDe = async (row: Activo) => {
        try {
            const blob = await assetService.downloadLabels({ activos_ids: [row.ACT_Activo] }, normalizeLanguage(i18n.resolvedLanguage));
            showBlob(blob, `etiqueta-${row.ACT_Codigo_Interno}.pdf`);
        } catch (error: unknown) {
            enqueueSnackbar(getApiErrorMessage(error, t('common.error_generic')), { variant: 'error' });
        }
    };

    // Menú «⋯»: solo las acciones válidas para el estado del activo y el rol.
    const accionesFila = (row: Activo): RowAction[] => {
        const def: Record<AccionActivo, Omit<RowAction, 'key'>> = {
            ver: { label: t('common.view'), icon: <VisibilityIcon fontSize="small" />, onClick: () => handleView(row) },
            editar: { label: t('common.edit'), icon: <EditIcon fontSize="small" />, onClick: () => handleEdit(row) },
            asignar: { label: t('row_actions.assign'), icon: <AssignmentIndIcon fontSize="small" />,
                onClick: () => abrirEntrega({ activos: [row], onDone: loadActivos }) },
            transferir: { label: t('row_actions.transfer'), icon: <SwapHorizIcon fontSize="small" />,
                onClick: () => abrirEntrega({ activos: [row], onDone: loadActivos }) },
            devolver: { label: t('row_actions.return'), icon: <AssignmentReturnIcon fontSize="small" />,
                onClick: () => abrirDevolucion({ activos: [row], onDone: loadActivos }) },
            mantenimiento: { label: t('row_actions.maintenance'), icon: <BuildIcon fontSize="small" />,
                onClick: () => navigate(`/mantenimiento?nuevo=${row.ACT_Activo}`) },
            ver_ticket: { label: t('row_actions.open_ticket'), icon: <BuildIcon fontSize="small" />, onClick: () => navigate('/mantenimiento') },
            hoja_vida: { label: t('row_actions.history'), icon: <HistoryIcon fontSize="small" />, onClick: () => handleView(row) },
            etiqueta: { label: t('row_actions.label'), icon: <QrCodeScannerIcon fontSize="small" />, onClick: () => void etiquetaDe(row) },
            baja: { label: t('assets.actions.decommission'), icon: <DeleteOutlineIcon fontSize="small" />,
                onClick: () => setBajaTarget(row), danger: true },
            instalar: { label: t('shared.install'), icon: <PlaceIcon fontSize="small" />, onClick: () => setInstalacion({ modo: 'instalar', activo: row }) },
            reubicar: { label: t('shared.move'), icon: <PlaceIcon fontSize="small" />, onClick: () => setInstalacion({ modo: 'instalar', activo: row }) },
            retirar: { label: t('shared.remove'), icon: <AssignmentReturnIcon fontSize="small" />, onClick: () => setInstalacion({ modo: 'retirar', activo: row }) },
            reportar_perdida: { label: t('row_actions.report_lost'), icon: <DeleteOutlineIcon fontSize="small" />,
                onClick: () => setBajaTarget(row), danger: true },
            completar: { label: t('assets.actions.complete'), icon: <EditIcon fontSize="small" />, onClick: () => navigate('/ingresos/por-completar') },
        };
        const uso = reglasDe(tipos.find((x) => x.TAC_Tipo_Activo === row.TAC_Tipo_Activo)).uso;
        return accionesDisponibles(getEstadoInfo(row.EOP_Estado_Operativo)?.EOP_Nombre, { canOperate, canAdminInventory }, uso, row.pending_completion)
            .filter((a) => a !== 'ver')
            .map((a) => ({ key: a, ...def[a] }));
    };

    const esAsignado = (a: Activo) => getEstadoInfo(a.EOP_Estado_Operativo)?.EOP_Nombre === 'Asignado';
    const describir = (a: Activo) => ({
        type: getTipoName(a.TAC_Tipo_Activo), brand: getMarcaName(a.MOD_Modelo), model: getModeloName(a.MOD_Modelo),
        status: stateLabel(t, getEstadoInfo(a.EOP_Estado_Operativo)?.EOP_Nombre),
    });

    // ── Ficha como página (/activos/:codigo); el diálogo queda como vista rápida ──
    const fichaComoPagina = !!codigo && detailOpen && !!selected;
    const presets = useMemo(() => ['En Bodega', 'Asignado', 'En Reparación']
        .map((nombre) => estados.find((e) => e.EOP_Nombre === nombre))
        .filter((e): e is EstadoOperativo => !!e)
        .map((e) => ({ nombre: stateLabel(t, e.EOP_Nombre), query: `estado=${e.EOP_Estado_Operativo}` })), [estados, t]);

    if (fichaComoPagina) {
        return (
            <>
                <AssetDetailDialog asPage open asset={selected} marcas={marcas} modelos={modelos} tipos={tipos} estados={estados}
                    onClose={cerrarFicha} onChanged={loadActivos} />
                <AssetDialog open={editOpen} onClose={(refresh) => { setEditOpen(false); if (refresh) loadActivos(); }}
                    assetToEdit={selected} />
            </>
        );
    }

    return (
        <Box>
            <PageHeader help="assets"
                title={t('assets.title')}
                badge={total}
                crumb={detailOpen && selected ? selected.ACT_Codigo_Interno : undefined}
                actions={(
                    <>
                        {/* En un teléfono la lista son tarjetas: columnas y vistas guardadas solo estorban. */}
                        <Box sx={{ display: { xs: 'none', sm: 'contents' } }}>
                        <TableSettingsMenu columnas={columnasConfigurables} ocultas={tabla.ocultas} densidad={tabla.densidad}
                            onAlternar={tabla.alternarColumna} onDensidad={tabla.cambiarDensidad} onRestablecer={tabla.restablecer} />
                        <SavedViewsMenu storageKey="activos" query={consultaVista} presets={presets}
                            onApply={(query) => setParams(new URLSearchParams(query), { replace: true })} />
                        </Box>
                        {canExport && <ExportMenuButton onExport={(lang) => downloadCsv(`/export/activos.csv?${new URLSearchParams(Object.entries({ q: q.trim(), tipo_activo_id: tipoFilter === 'all' ? '' : String(tipoFilter), estado_operativo_id: estadoFilter === 'all' ? '' : String(estadoFilter) }).filter(([, v]) => v !== '')).toString()}`, 'activos.csv', lang)} />}
                        {canOperate && (
                            <Button variant="outlined" startIcon={<AssignmentIndIcon />} onClick={() => abrirEntrega({ onDone: loadActivos })}>
                                {t('handover.button')}
                            </Button>
                        )}
                        {canRegisterAssets && (
                            <Tooltip title={t('shortcuts.hint_new')} describeChild>
                                <Button variant="contained" startIcon={<AddIcon />} onClick={handleNew}>
                                    {t('assets.new_btn')}
                                </Button>
                            </Tooltip>
                        )}
                    </>
                )}
            />

            <AssetsFilters search={searchTerm} onSearch={setSearchTerm} type={tipoFilter} state={estadoFilter}
                types={tipos} states={estados} onChange={(f) => setFiltros(f)} activeCount={activeFilters} />

            <AssetDialog
                open={editOpen}
                assetToEdit={selected && !detailOpen ? selected : null}
                onClose={(refresh) => { setEditOpen(false); if (!detailOpen) setSelected(null); if (refresh) loadActivos(); }}
            />
            <AssetDetailDialog
                open={detailOpen}
                asset={selected}
                marcas={marcas}
                modelos={modelos}
                tipos={tipos}
                estados={estados}
                onClose={cerrarFicha}
                onChanged={loadActivos}
            />

            <DataTableShell
                columns={[
                    ...(seleccionable ? [{
                        key: 'select',
                        padding: 'checkbox' as const,
                        label: (
                            <Checkbox color="primary" indeterminate={someVisibleSelected} checked={allVisibleSelected}
                                onChange={handleToggleVisibleSelection} inputProps={{ 'aria-label': t('assets.labels.select_visible') }} />
                        ),
                    }] : []),
                    { key: 'code', label: t('assets.table.code'), serverSortable: true, phone: 'title' },
                    { key: 'type', label: t('assets.table.type') },
                    { key: 'brand', label: t('assets.dialog.brand') },
                    { key: 'model', label: t('assets.dialog.model') },
                    { key: 'serial', label: t('assets.table.serial'), serverSortable: true },
                    { key: 'host', label: t('assets.table.host'), serverSortable: true },
                    ...(verCustodio ? [{ key: 'custodian', label: t('assets.table.custodian') }] : []),
                    { key: 'status', label: t('assets.table.status'), phone: 'emphasis' },
                    { key: 'actions', label: t('assets.table.actions'), align: 'right' },
                ]}
                rows={activos}
                loading={loading}
                hiddenColumns={columnasOcultas}
                sort={orden}
                onSortChange={(s) => { setOrden(s); setFiltros({}, true); }}
                density={tabla.densidad}
                total={total}
                page={page}
                rowsPerPage={rowsPerPage}
                onPageChange={(p) => setFiltros({ p: p || null }, false)}
                onRowsPerPageChange={(n) => setFiltros({ n: n === 25 ? null : n })}
                emptyTitle={activeFilters ? t('bulk.no_matches') : t('assets.table.empty')}
                emptyAction={activeFilters ? { label: t('views.clear'), onClick: () => setParams(new URLSearchParams(), { replace: true }) } : undefined}
                toolbar={seleccionable && selectedCount > 0 ? (
                    <AssetsBulkToolbar selection={seleccion} describe={describir} isAssigned={esAsignado}
                        onClear={limpiarSeleccion} onDone={tras} onBatchEdit={setEdicionLote} onBatchDecommission={setBajaLote} />
                ) : undefined}
                renderRow={(row) => {
                    const isSelected = seleccion.has(row.ACT_Activo);
                    return (
                        <TableRow key={row.ACT_Activo} hover selected={isSelected} sx={{ cursor: 'pointer' }}
                            onClick={(e) => { if (!(e.target as HTMLElement).closest('button, input')) handleView(row); }}>
                            {seleccionable && (
                                <TableCell padding="checkbox">
                                    <Checkbox color="primary" checked={isSelected} onChange={() => handleToggleAssetSelection(row)}
                                        inputProps={{ 'aria-label': t('assets.labels.select_asset', { code: row.ACT_Codigo_Interno }) }} />
                                </TableCell>
                            )}
                            <TableCell sx={{ fontWeight: 'bold' }}>{row.ACT_Codigo_Interno}</TableCell>
                            <TableCell>{getTipoName(row.TAC_Tipo_Activo)}</TableCell>
                            <TableCell>{getMarcaName(row.MOD_Modelo)}</TableCell>
                            <TableCell>{getModeloName(row.MOD_Modelo)}</TableCell>
                            <TableCell>{serialLabel(row.ACT_Serie_Fabricante, t('assets.table.no_serial'))}</TableCell>
                            <TableCell>{row.ACT_Hostname || '—'}</TableCell>
                            {verCustodio && <TableCell>{row.custodio || '—'}</TableCell>}
                            <TableCell>
                                <StatusChip label={stateLabel(t, getEstadoInfo(row.EOP_Estado_Operativo)?.EOP_Nombre)} variant={stateVariant(getEstadoInfo(row.EOP_Estado_Operativo)?.EOP_Nombre)} />
                            </TableCell>
                            <TableCell align="right">
                                <Tooltip title={t('common.view') as string}>
                                    <IconButton size="small" onClick={() => handleView(row)} aria-label={t('common.view')}>
                                        <VisibilityIcon fontSize="small" />
                                    </IconButton>
                                </Tooltip>
                                <RowActionsMenu actions={accionesFila(row)} label={t('row_actions.menu', { code: row.ACT_Codigo_Interno })} />
                            </TableCell>
                        </TableRow>
                    );
                }}
            />
            <BajaDialog open={!!bajaTarget} activo={bajaTarget} lostOnly={catalogSlug(getEstadoInfo(bajaTarget?.EOP_Estado_Operativo ?? 0)?.EOP_Nombre ?? '') === 'asignado'} onClose={(changed) => { setBajaTarget(null); if (changed) loadActivos(); }} />
            <InstalacionAreaDialog modo={instalacion?.modo ?? null} activo={instalacion?.activo ?? null}
                onClose={(changed) => { setInstalacion(null); if (changed) loadActivos(); }} />
            <BatchEditDialog open={!!edicionLote} activos={edicionLote ?? []}
                onClose={(changed) => { setEdicionLote(null); if (changed) loadActivos(); }} />
            <BajaDialog open={!!bajaLote} activo={null} activos={bajaLote ?? []} onClose={(changed) => { setBajaLote(null); if (changed) tras(); }} />
        </Box>
    );
};

import type { ReactNode } from 'react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Paper, Box, Button, Chip, CircularProgress, DialogActions, DialogContent, DialogTitle, IconButton, Stack, Tab, Tabs, Typography } from '@mui/material';
import CloseIcon from '@mui/icons-material/Close';
import HistoryIcon from '@mui/icons-material/History';
import AppsIcon from '@mui/icons-material/Apps';
import AttachFileIcon from '@mui/icons-material/AttachFile';
import AccountBalanceIcon from '@mui/icons-material/AccountBalance';
import { AssetValuationSection } from '../accounting/AssetValuationSection';
import InfoOutlinedIcon from '@mui/icons-material/InfoOutlined';
import ExtensionIcon from '@mui/icons-material/Extension';
import AssignmentIndIcon from '@mui/icons-material/AssignmentInd';
import UndoIcon from '@mui/icons-material/Undo';
import SwapHorizIcon from '@mui/icons-material/SwapHoriz';
import BuildIcon from '@mui/icons-material/Build';
import EditIcon from '@mui/icons-material/Edit';
import PictureAsPdfIcon from '@mui/icons-material/PictureAsPdf';
import DeleteForeverIcon from '@mui/icons-material/DeleteForever';
import { useNavigate } from 'react-router-dom';
import { PageHeader, KardexTimeline } from '../../components/ui';
import OpacityIcon from '@mui/icons-material/Opacity';
import PlaceIcon from '@mui/icons-material/Place';
import { ConsumiblesEquipo } from './ConsumiblesEquipo';
import { AssetSpecsSection } from './AssetSpecsSection';
import { NetworkSection } from '../network/NetworkSection';
import { AssetSoftwareTab } from './AssetSoftwareTab';
import { normalizeName, statusChipColor } from './assetDetailHelpers';
import { InstalacionAreaDialog } from '../operations/InstalacionAreaDialog';
import type { EstadoInstalacion } from '../operations/movementService';
import { reglasDe } from '../../utils/clasesActivo';
import { usePermissions } from '../../hooks/usePermissions';
import { inventarioService } from '../../api/inventarioService';
import { aprobacionService } from '../../api/aprobacionService';
import type { KardexEvento } from '../../types/kardex';
import { normalizeLanguage } from '../../types/language';
import { formatDate } from '../../utils/dates';
import { typeLabel } from '../../utils/catalogLabels';
import { BajaDialog } from './BajaDialog';
import { HostnameSwapDialog } from './HostnameSwapDialog';
import { ComponentesSection } from './ComponentesSection';
import { DevolucionDialog } from '../operations/DevolucionDialog';
import { AssignmentDialog } from '../operations/AssignmentDialog';
import { useTranslation } from 'react-i18next';
import { useCatalogLabel } from '../../hooks/useCatalogo';
import { stateLabel } from '../../utils/catalogLabels';
import { useSnackbar } from 'notistack';
import { AttachmentsSection } from '../attachments/AttachmentsSection';
import { PrinterCartridgesSection } from '../alerts/PrinterCartridgesSection';
import { SectionCard } from '../../components/ui';
import { assetSubtitle, serialLabel } from '../../utils/assetDisplay';
import { Activo, EstadoOperativo, Marca, Modelo, TipoActivo } from '../../types/inventory';
import { assetService, InstalacionDetalle } from './assetService';
import { catalogService } from '../catalogs/catalogService';
import client from '../../api/axios';
import { getApiErrorMessage } from '../../api/errors';
import type { Movimiento } from '../../types/traceability';
import { formatMoney } from '../../utils/currency';
import { Dialog } from '../../components/ui/Dialog';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { LIVE } from '../../hooks/liveResources';
const SIN_DATOS: never[] = [];
interface Props {
    open: boolean;
    asset: Activo | null;
    marcas?: Marca[];
    modelos?: Modelo[];
    tipos?: TipoActivo[];
    estados?: EstadoOperativo[];
    onClose: () => void;
    onChanged?: () => void;
    /** Ficha como página (/activos/:codigo) en vez de diálogo (vista rápida). */
    asPage?: boolean;
    /** Reportar una falla sin salir de la pantalla (el escáner abre su propio diálogo). */
    onRepair?: () => void;
}
interface SummaryItem {
    label: string;
    value: ReactNode;
    monospace?: boolean;
}
export const AssetDetailDialog = ({ open, asset: assetProp, marcas: marcasProp = SIN_DATOS, modelos: modelosProp = SIN_DATOS, tipos: tiposProp = SIN_DATOS, estados: estadosProp = SIN_DATOS, onClose, onChanged, asPage, onRepair, }: Props) => {
    const { t, i18n } = useTranslation();
    const motivoBaja = useCatalogLabel('motivos-baja');
    const destinoBaja = useCatalogLabel('destinos-baja');
    const { enqueueSnackbar } = useSnackbar();
    const navigate = useNavigate();
    // Contabilidad ve el activo y su valor, sin custodios ni historial; Consulta,
    // el inventario sin costos ni software. Lo que el rol no ve no se pide.
    const { canOperate, canOperateWithCode, canAdminInventory, canSeeCosts, canSeeInventory, canSeePeople, canReadControl, canSeeAssetValue, isScanner } = usePermissions();
    const [kardex, setKardex] = useState<KardexEvento[]>([]);
    // Lo que cambia un diálogo de la ficha (estado, sede, instalación, hostname) se vuelve a leer aquí: quien la abrió
    // (el escáner, el tablero) no siempre vuelve a entregar el equipo.
    const [fresco, setFresco] = useState<Activo | null>(null);
    useEffect(() => { setFresco(null); }, [assetProp]);
    const asset = fresco && assetProp && fresco.ACT_Activo === assetProp.ACT_Activo ? fresco : assetProp;
    const refrescarEquipo = useCallback(async () => {
        if (!assetProp) return;
        try {
            const a = await assetService.getActivo(assetProp.ACT_Activo);
            setFresco(a);
        } catch { /* la ficha sigue con lo que tenía; la carga del resto avisa si falla */ }
    }, [assetProp]);
    // Baja solicitada y pendiente de aprobación: el equipo queda congelado.
    const [bajaPendiente, setBajaPendiente] = useState(false);
    const [dialogo, setDialogo] = useState<'asignar' | 'devolver' | 'baja' | 'instalar' | 'retirar' | 'hostname' | null>(null);
    // Equipo compartido: área donde está instalado y su responsable.
    const [instalacion, setInstalacion] = useState<EstadoInstalacion | null>(null);
    const [tab, setTab] = useState(0);
    // Abierta desde el escáner o el tablero no recibe catálogos: los carga ella misma.
    const [catalogos, setCatalogos] = useState<{ marcas: Marca[]; modelos: Modelo[]; tipos: TipoActivo[]; estados: EstadoOperativo[] } | null>(null);
    const faltanCatalogos = estadosProp.length === 0;
    useEffect(() => {
        if (!open || !faltanCatalogos || catalogos)
            return;
        let vivo = true;
        Promise.all([assetService.getMarcas(), catalogService.getModelosFlat(), assetService.getTipos(), assetService.getEstados()])
            .then(([ma, mo, ti, es]) => { if (vivo) setCatalogos({ marcas: ma, modelos: mo as Modelo[], tipos: ti, estados: es }); })
            .catch(() => undefined);
        return () => { vivo = false; };
    }, [open, faltanCatalogos, catalogos]);
    const marcas = (marcasProp.length ? marcasProp : catalogos?.marcas ?? []) as Marca[];
    const modelos = (modelosProp.length ? modelosProp : catalogos?.modelos ?? []) as Modelo[];
    const tipos = (tiposProp.length ? tiposProp : catalogos?.tipos ?? []) as TipoActivo[];
    const estados = (estadosProp.length ? estadosProp : catalogos?.estados ?? []) as EstadoOperativo[];
    const [instalaciones, setInstalaciones] = useState<InstalacionDetalle[]>([]);
    const [historial, setHistorial] = useState<Movimiento[]>([]);
    const [loading, setLoading] = useState(false);
    // El indicador de carga solo en la primera carga de cada equipo: una recarga en vivo cambiaba el historial
    // por el indicador, desmontaba la lista y cerraba el detalle de evento que la persona tenía abierto.
    const cargoEquipo = useRef<string | null>(null);
    useEffect(() => {
        setInstalacion(null);
        if (open && asset?.ACT_Instalado) {
            client.get<EstadoInstalacion>(`/trazabilidad/instalacion/${asset.ACT_Activo}`).then((r) => setInstalacion(r.data)).catch(() => setInstalacion(null));
        }
    }, [open, asset?.ACT_Activo, asset?.ACT_Instalado]);
    const latest = useLatestRequest();
    const loadAll = useCallback(async () => {
        const isLatest = latest();
        if (!assetProp)
            return;
        const primera = cargoEquipo.current !== assetProp.ACT_Activo;
        if (primera)
            setLoading(true);
        try {
            const [ins, hist, kdx, pend] = await Promise.all([
                canSeePeople ? assetService.getInstalaciones(assetProp.ACT_Activo, true) : Promise.resolve([]),
                canSeeInventory ? assetService.getHistorial(assetProp.ACT_Activo) : Promise.resolve([]),
                canSeeInventory ? inventarioService.kardex({ activo_id: assetProp.ACT_Activo }, 300) : Promise.resolve({ items: [] }),
                // Solo los roles que el backend deja leer aprobaciones (TECNICO recibiría 403).
                canReadControl
                    ? aprobacionService.listar({ activo_id: assetProp.ACT_Activo, estado: 'PENDIENTE' }).catch(() => [])
                    : Promise.resolve([]),
            ]);
            // Al pasar a otro equipo, el historial del anterior no reemplaza al del nuevo.
            if (!isLatest())
                return;
            setBajaPendiente(pend.some((a) => a.APR_Tipo === 'BAJA'));
            setInstalaciones(ins);
            setHistorial(hist);
            setKardex(kdx.items);
            cargoEquipo.current = assetProp.ACT_Activo;
        }
        catch {
            if (isLatest())
                enqueueSnackbar(t('common.error_loading'), { variant: 'error' });
        }
        finally {
            if (isLatest())
                setLoading(false);
        }
    }, [assetProp, enqueueSnackbar, latest, t, canSeePeople, canSeeInventory, canReadControl]);
    const recargar = useCallback(() => { void loadAll(); if (open) void refrescarEquipo(); }, [loadAll, open, refrescarEquipo]);
    useLiveRefresh(recargar, { resources: [...LIVE.equipos, ...LIVE.personas, ...LIVE.software, ...LIVE.consumibles] });
    // Con cada aviso en vivo la página entrega el mismo equipo como objeto nuevo: se recargan los datos,
    // pero la pestaña vuelve al inicio solo al abrir la ficha o al cambiar de equipo.
    const assetId = asset?.ACT_Activo;
    useEffect(() => {
        if (open && assetId)
            setTab(0);
    }, [open, assetId]);
    useEffect(() => {
        if (open && assetProp)
            loadAll();
    }, [open, assetProp, loadAll]);
    if (!asset)
        return null;
    // Custodia vigente (movimiento abierto) para el resumen y las acciones.
    const abierto = historial.find((m) => !m.MOV_Fecha_Devolucion);
    const custodia = abierto ? {
        persona: abierto.persona ? `${abierto.persona.PER_Primer_Nombre} ${abierto.persona.PER_Primer_Apellido}` : '—',
        area: abierto.area?.ARE_Nombre ?? '—',
    } : null;
    const modelo = modelos.find((item) => item.MOD_Modelo === asset.MOD_Modelo);
    const marca = modelo ? marcas.find((item) => item.MAR_Marca === modelo.MAR_Marca) : undefined;
    const tipo = tipos.find((item) => item.TAC_Tipo_Activo === asset.TAC_Tipo_Activo);
    // Lo que admite el equipo según su clase (una impresora no lleva software ni se asigna a una persona).
    const reglas = reglasDe(tipo);
    const compartido = reglas.uso === 'COMPARTIDO';
    const instalado = !!asset.ACT_Instalado;
    const estado = estados.find((item) => item.EOP_Estado_Operativo === asset.EOP_Estado_Operativo);
    // Ficha como centro de acciones: la acción principal depende del estado.
    const estadoSlug = normalizeName(estado?.EOP_Nombre ?? '');
    const deBaja = estadoSlug === 'baja' || bajaPendiente;
    const esComponente = !!asset.ACT_Activo_Padre;
    const summaryItems: SummaryItem[] = [
        { label: t('assets.dialog.type'), value: tipo ? typeLabel(t, tipo.TAC_Nombre) : asset.TAC_Tipo_Activo },
        { label: t('assets.dialog.brand'), value: marca?.MAR_Nombre ?? '-' },
        { label: t('assets.dialog.model'), value: modelo?.MOD_Nombre ?? asset.MOD_Modelo },
        { label: t('assets.table.status'), value: estado ? stateLabel(t, estado.EOP_Nombre) : asset.EOP_Estado_Operativo },
        { label: t('assets.dialog.purchase_date'), value: formatDate(asset.ACT_Fecha_Compra, i18n.language) },
        { label: t('assets.detail.warranty'), value: asset.ACT_Fin_Garantia ? formatDate(asset.ACT_Fin_Garantia, i18n.language) : '-' },
        ...(canSeeInventory && !compartido ? [canSeePeople
            ? { label: t('assets.detail.custodian'), value: custodia ? `${custodia.persona} · ${custodia.area}` : t('assets.detail.no_custodian') }
            : { label: t('assets.detail.assigned_in'), value: custodia ? custodia.area : t('assets.detail.no_custodian') }] : []),
        ...(abierto?.MOV_Fecha_Prevista_Devolucion ? [{ label: t('kardex_detail.expected_return'), value: formatDate(abierto.MOV_Fecha_Prevista_Devolucion, i18n.language) }] : []),
        ...(compartido ? [{ label: t('shared.installed_in'), value: instalado && instalacion
            ? `${instalacion.area ?? '—'}${instalacion.responsable ? ` · ${t('shared.responsible')}: ${instalacion.responsable}` : ''}`
            : t('shared.not_installed') }] : []),
        { label: t('asset_class.field'), value: t(`asset_class.names.${reglas.clase}`) },
        ...(canSeeCosts ? [{ label: t('assets.dialog.cost'), value: formatMoney(asset.ACT_Costo, asset.ACT_Moneda, i18n.language) }] : []),
        { label: t('assets.table.serial'), value: serialLabel(asset.ACT_Serie_Fabricante, t('assets.table.no_serial')), monospace: true },
    ];
    const cerrarDialogo = (changed: boolean) => {
        setDialogo(null);
        if (changed) {
            loadAll();
            void refrescarEquipo();
            onChanged?.();
        }
    };
    const pestanas = (<>
        {tab === 0 && (<Stack spacing={2}>
            <SectionCard title={t('assets.detail.summary_title')} subtitle={t('assets.detail.summary_hint')} icon={<InfoOutlinedIcon fontSize="small"/>} actions={<Chip size="small" color={statusChipColor(estado?.EOP_Nombre)} variant="outlined" label={estado ? stateLabel(t, estado.EOP_Nombre) : t('common.unknown')}/>}>
              <Box sx={{
                display: 'grid',
                gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, minmax(0, 1fr))', md: 'repeat(4, minmax(0, 1fr))' },
                gap: 1,
            }}>
                {summaryItems.map((item) => (<Box key={item.label} sx={{ minWidth: 0, py: 0.5 }}>
                    <Typography variant="caption" color="text.secondary" sx={{ fontWeight: 700 }}>
                      {item.label}
                    </Typography>
                    <Typography variant="body2" sx={{
                    mt: 0.25,
                    fontFamily: item.monospace ? 'monospace' : undefined,
                    overflowWrap: 'anywhere',
                    wordBreak: 'break-word',
                }}>
                      {item.value}
                    </Typography>
                  </Box>))}
              </Box>
            </SectionCard>

            <AssetSpecsSection key={asset.ACT_Activo} assetId={asset.ACT_Activo} assetTypeId={asset.TAC_Tipo_Activo} canEdit={canOperate}/>
            {canSeeInventory && !isScanner && <NetworkSection key={`red-${asset.ACT_Activo}`} assetId={asset.ACT_Activo} expected={reglas.red} canEdit={canOperate && !deBaja}/>}
          </Stack>)}

        {tab === 1 && <AssetSoftwareTab key={asset.ACT_Activo} assetId={asset.ACT_Activo} installs={instalaciones} loading={loading} onChanged={() => { loadAll(); onChanged?.(); }}/>}

        {tab === 2 && (<SectionCard title={t('components.title')} subtitle={t('components.subtitle')} icon={<ExtensionIcon fontSize="small"/>}>
            <ComponentesSection activoId={asset.ACT_Activo} tipoEquipo={asset.TAC_Tipo_Activo} tipos={tipos} equipo={asset} canCreate={canAdminInventory} canOperate={canOperate && !deBaja} onChanged={() => { loadAll(); onChanged?.(); }}/>
          </SectionCard>)}

        {tab === 3 && (<SectionCard title={t('assets.detail.history_title')} subtitle={t('assets.detail.history_hint')} icon={<HistoryIcon fontSize="small"/>}>
            {loading ? (<Box display="flex" justifyContent="center" py={3}><CircularProgress /></Box>) : <KardexTimeline eventos={kardex}/>}
          </SectionCard>)}

        {tab === 4 && (<SectionCard title={t('assets.detail.attachments_title')} icon={<AttachFileIcon fontSize="small"/>}>
            <AttachmentsSection owner={{ kind: 'activos', id: asset.ACT_Activo }}/>
          </SectionCard>)}

        {tab === 5 && (<SectionCard title={t('asset_supplies.title')} subtitle={t('asset_supplies.subtitle')} icon={<OpacityIcon fontSize="small"/>}>
            <PrinterCartridgesSection assetId={asset.ACT_Activo}/>
            <ConsumiblesEquipo activoId={asset.ACT_Activo}/>
          </SectionCard>)}

        {tab === 6 && canSeeAssetValue && (<SectionCard title={t('accounting.asset_tab_title')} subtitle={t('accounting.asset_tab_subtitle')} icon={<AccountBalanceIcon fontSize="small"/>}>
            <AssetValuationSection activoId={asset.ACT_Activo}/>
          </SectionCard>)}
    </>);
    const porCompletar = !!asset.pending_completion;
    const accionesYPestanas = (<>
      {(canOperateWithCode || deBaja) && (<Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ px: 3, pb: 1.5 }}>
          {bajaPendiente && (<Chip color="warning" label={t('assets.detail.decommission_pending')}/>)}
          {deBaja && !bajaPendiente && (<Chip color="error" label={t('assets.detail.decommissioned_info', {
                reason: motivoBaja(asset.ACT_Baja_Motivo),
                destination: destinoBaja(asset.ACT_Baja_Destino),
            })}/>)}
          {canOperate && !porCompletar && compartido && !deBaja && !esComponente && estadoSlug !== 'en reparacion' && (<Button size="small" variant="contained" startIcon={<PlaceIcon />} onClick={() => setDialogo('instalar')}>
              {t(instalado ? 'shared.move' : 'shared.install')}
            </Button>)}
          {canOperate && compartido && instalado && !deBaja && estadoSlug !== 'en reparacion' && (<Button size="small" startIcon={<UndoIcon />} onClick={() => setDialogo('retirar')}>
              {t('shared.remove')}
            </Button>)}
          {canOperate && porCompletar && (<Button size="small" variant="contained" startIcon={<EditIcon />} onClick={() => { onClose(); navigate('/ingresos/por-completar'); }}>
              {t('assets.actions.complete')}
            </Button>)}
          {canOperateWithCode && !porCompletar && !compartido && reglas.uso !== 'INSUMO' && !deBaja && !esComponente && !custodia && estadoSlug !== 'en reparacion' && (<Button size="small" variant="contained" startIcon={<AssignmentIndIcon />} onClick={() => setDialogo('asignar')}>
              {t('assets.actions.assign')}
            </Button>)}
          {canOperateWithCode && custodia && (<Button size="small" variant="contained" startIcon={<UndoIcon />} onClick={() => setDialogo('devolver')}>
              {t('assets.actions.return')}
            </Button>)}
          {canOperateWithCode && custodia && (<Button size="small" startIcon={<AssignmentIndIcon />} onClick={() => setDialogo('asignar')}>
              {t('assets.actions.transfer')}
            </Button>)}
          {canOperateWithCode && !porCompletar && !deBaja && estadoSlug !== 'en reparacion' && (<Button size="small" startIcon={<BuildIcon />} onClick={() => { if (onRepair) { onRepair(); return; } onClose(); navigate(`/mantenimiento?nuevo=${asset.ACT_Activo}`); }}>
              {t('assets.actions.maintenance')}
            </Button>)}
          {canOperate && !porCompletar && !deBaja && (reglas.red || !!asset.ACT_Hostname) && (<Button size="small" startIcon={<SwapHorizIcon />} onClick={() => setDialogo('hostname')}>
              {t('assets.actions.swap_hostname')}
            </Button>)}
          {canSeeInventory && <Button size="small" startIcon={<PictureAsPdfIcon />} onClick={() => inventarioService.hojaDeVida(asset.ACT_Activo, normalizeLanguage(i18n.language)).catch((err) => enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' }))}>
            {t('assets.actions.history_pdf')}
          </Button>}
          {canAdminInventory && !deBaja && !custodia && !instalado && (<Button size="small" color="error" startIcon={<DeleteForeverIcon />} onClick={() => setDialogo('baja')}>
              {t('assets.actions.decommission')}
            </Button>)}
          {canAdminInventory && !deBaja && !!custodia && !bajaPendiente && (<Button size="small" color="error" startIcon={<DeleteForeverIcon />} onClick={() => setDialogo('baja')}>
              {t('row_actions.report_lost')}
            </Button>)}
        </Stack>)}

      <Tabs value={tab} onChange={(_, v: number) => setTab(v)} variant="scrollable" allowScrollButtonsMobile sx={{ borderBottom: 1, borderColor: 'divider' }}>
        <Tab value={0} icon={<InfoOutlinedIcon />} iconPosition="start" label={t('assets.detail.tab_info')}/>
        {canSeePeople && reglas.software && <Tab value={1} icon={<AppsIcon />} iconPosition="start" label={t('software.installed_on_asset')}/>}
        {(reglas.componentes || reglas.uso === 'COMPONENTE') && <Tab value={2} icon={<ExtensionIcon />} iconPosition="start" label={t('components.tab')}/>}
        {canSeeInventory && <Tab value={3} icon={<HistoryIcon />} iconPosition="start" label={t('assets.detail.tab_history')}/>}
        {canSeeInventory && <Tab value={4} icon={<AttachFileIcon />} iconPosition="start" label={t('assets.detail.tab_attachments')}/>}
        {reglas.consumibles && canSeeInventory && <Tab value={5} icon={<OpacityIcon />} iconPosition="start" label={t('asset_supplies.tab')}/>}
        {canSeeAssetValue && <Tab value={6} icon={<AccountBalanceIcon />} iconPosition="start" label={t('accounting.asset_tab')}/>}
      </Tabs>

    </>);
    const subdialogos = (<>
      <AssignmentDialog open={dialogo === 'asignar'} activoInicial={asset} onClose={(refresh) => cerrarDialogo(!!refresh)}/>
      <DevolucionDialog open={dialogo === 'devolver'} activo={asset} custodio={custodia?.persona} onClose={cerrarDialogo}/>
      <BajaDialog open={dialogo === 'baja'} activo={asset} lostOnly={!!custodia} onClose={cerrarDialogo}/>
      {dialogo === 'hostname' && <HostnameSwapDialog asset={asset} onClose={(updated) => cerrarDialogo(!!updated)}/>}
      <InstalacionAreaDialog modo={dialogo === 'instalar' || dialogo === 'retirar' ? dialogo : null} activo={asset} onClose={cerrarDialogo}/>
    </>);
    if (asPage) {
        return (<Box>
      <PageHeader title={asset.ACT_Codigo_Interno} subtitle={assetSubtitle(asset.ACT_Hostname, asset.ACT_Serie_Fabricante, t('assets.table.no_serial'))}
        crumb={asset.ACT_Codigo_Interno}
        actions={<Button variant="outlined" onClick={onClose}>{t('asset_page.back_to_list')}</Button>}/>
      <Paper variant="outlined" sx={{ pt: 1.5 }}>
        {accionesYPestanas}
        <Box sx={{ p: { xs: 1.5, md: 2.5 } }}>{pestanas}</Box>
      </Paper>
      {subdialogos}
    </Box>);
    }
    return (<Dialog open={open} onClose={onClose} maxWidth="lg" fullWidth>
      <DialogTitle sx={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 2 }}>
        <Box sx={{ minWidth: 0 }}>
          <Typography variant="h6" sx={{ overflowWrap: 'anywhere' }}>{asset.ACT_Codigo_Interno}</Typography>
          <Typography variant="caption" color="text.secondary" sx={{ overflowWrap: 'anywhere' }}>
            {assetSubtitle(asset.ACT_Hostname, asset.ACT_Serie_Fabricante, t('assets.table.no_serial'))}
          </Typography>
        </Box>
        <IconButton onClick={onClose} aria-label={t('common.close')}>
          <CloseIcon />
        </IconButton>
      </DialogTitle>

      {accionesYPestanas}
      <DialogContent dividers>
        {pestanas}
      </DialogContent>
      <DialogActions>
        {canOperate && (<Button onClick={() => { onClose(); navigate(`/activos/${encodeURIComponent(asset.ACT_Codigo_Interno)}`); }}>
            {t('asset_page.open_as_page')}
          </Button>)}
        <Button onClick={onClose}>{t('common.close')}</Button>
      </DialogActions>
      {subdialogos}
    </Dialog>);
};

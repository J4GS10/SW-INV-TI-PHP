import { useCallback, useEffect, useState } from 'react';
import { Alert, Box, Button, Chip, CircularProgress, MenuItem, Skeleton, Stack, TableCell, TableRow, TextField, Typography } from '@mui/material';
import FileDownloadIcon from '@mui/icons-material/FileDownload';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { DataTableShell, PageHeader, PageTabs } from '../../components/ui';
import { usePageTab } from '../../hooks/usePageTab';
import { inventarioService } from '../../api/inventarioService';
import { getApiErrorMessage } from '../../api/errors';
import { useSedes } from '../../hooks/useSedes';
import { usePermissions } from '../../hooks/usePermissions';
import { formatMoney } from '../../utils/currency';
import { formatDate, formatDateTimeValue } from '../../utils/dates';
import { ReopenMonthDialog } from './ReopenMonthDialog';
import { useConfirm } from '../../components/confirm-context';
import { normalizeLanguage } from '../../types/language';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { LIVE } from '../../hooks/liveResources';
import { monthName } from '../../utils/dates';

type Fila = Record<string, string | number | null>;
interface Cierre {
  frozen?: boolean;
  closed_by?: string | null;
  /** Se cerró para todas las sedes: aquí se ve la parte de esta, y se reabre desde «Todas las sedes». */
  all_sites_close?: boolean;
  /** Solo en un mes sin cerrar: trabajo sin resolver que ya no entraría en sus cifras. */
  pendientes?: { aprobaciones: number; ingresos: number };
  /** Cierres anteriores del mes que un ADMIN_TI reabrió: la foto no se borra, queda aquí con el motivo. */
  reopenings?: { closed_at: string; closed_by: string | null; reopened_at: string; reopened_by: string | null; reason: string }[];
  activos: Fila[]; altas: Fila[]; bajas: Fila[]; consumibles: Fila[]; licencias: Fila[];
  mantenimiento: Fila[];
  /** Entradas sin documento y salidas sin destinatario (no está en los meses cerrados antes de la 1.3.1). */
  manuales?: Fila[];
  /** Mes cerrado cuyo saldo final es el inicial de este, «AAAA-MM». */
  periodo_enlazado?: string | null;
}

const VISTAS = ['activos', 'altas', 'bajas', 'consumibles', 'manuales', 'mantenimiento', 'licencias'] as const;
type Vista = (typeof VISTAS)[number];

/**
 * Cierre mensual para Contabilidad: valor del inventario al inicio y al cierre
 * del mes, altas y bajas, consumibles valorizados,
 * licencias vigentes y mantenimiento, por sede y moneda (sin convertir).
 */
export const CierreMensualPage = () => {
  const { t, i18n } = useTranslation();
  const confirm = useConfirm();
  const { enqueueSnackbar } = useSnackbar();
  const { sedes } = useSedes();
  const hoy = new Date();
  const { canAdminInventory } = usePermissions();
  const [anio, setAnio] = useState(hoy.getFullYear());
  // Del año en curso hacia atrás, hasta 2000.
  const anios = Array.from({ length: hoy.getFullYear() - 1999 }, (_, i) => hoy.getFullYear() - i);
  const [mes, setMes] = useState(hoy.getMonth() + 1);
  const [sede, setSede] = useState<number | ''>('');
  const [datos, setDatos] = useState<Cierre | null>(null);
  const [vista, setVista] = usePageTab(VISTAS);
  const [cargando, setCargando] = useState(true);
  const [reabriendo, setReabriendo] = useState(false);
  const [guardando, setGuardando] = useState(false);

  const latest = useLatestRequest();
  const cargar = useCallback(async () => {
    const isLatest = latest();
    setCargando(true);
    try {
      const datos = await inventarioService.cierreMensual(anio, mes, sede === '' ? undefined : sede);
      // Al cambiar de mes o de sede, la respuesta del anterior no reemplaza a la del nuevo.
      if (!isLatest()) return;
      setDatos(datos);
    } catch (err) {
      if (isLatest()) enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' });
    } finally {
      if (isLatest()) setCargando(false);
    }
  }, [anio, mes, sede, enqueueSnackbar, latest, t]);

  useEffect(() => { cargar(); }, [cargar]);
  useLiveRefresh(cargar, { resources: [...LIVE.contabilidad] });

  const dinero = (v: string | number | null, moneda: string | number | null) =>
    (v == null ? '—' : formatMoney(Number(v), String(moneda ?? 'GTQ'), i18n.language));
  const nombreMes = monthName(mes, i18n.language);
  // Solo se congela un mes terminado; la API rechaza los demás, así que no se ofrece.
  const mesTerminado = anio < hoy.getFullYear() || (anio === hoy.getFullYear() && mes < hoy.getMonth() + 1);
  const pendientes = datos?.pendientes ?? { aprobaciones: 0, ingresos: 0 };
  const cerrarMes = async () => {
    const seguro = await confirm({
      title: t('month_end.close_confirm_title', { month: nombreMes, year: anio }),
      // Lo que sigue sin resolver ya no entrará en las cifras de este mes: se avisa antes de congelar.
      message: [
        pendientes.ingresos > 0 ? t('month_end.pending_receipts', { count: pendientes.ingresos }) : '',
        pendientes.aprobaciones > 0 ? t('month_end.pending_approvals', { count: pendientes.aprobaciones }) : '',
        t('month_end.close_confirm_message'),
      ].filter(Boolean).join(' '),
      confirmText: t('month_end.close'),
      destructive: true,
    });
    if (!seguro) return;
    setGuardando(true);
    try {
      // Lo que devuelve el cierre manda: una carga que seguía en curso (p. ej. la de la sede recién elegida)
      // ya no lo reemplaza con el mes todavía abierto.
      const vigente = latest();
      const cerrado = await inventarioService.cerrarMes(anio, mes, sede === '' ? undefined : sede);
      if (vigente()) setDatos(cerrado);
      enqueueSnackbar(t('month_end.closed_ok'), { variant: 'success' });
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setGuardando(false);
    }
  };
  const reabrirMes = async (motivo: string) => {
    setGuardando(true);
    try {
      const vigente = latest();
      const reabierto = await inventarioService.reabrirMes(anio, mes, sede === '' ? undefined : sede, motivo);
      if (vigente()) setDatos(reabierto);
      setReabriendo(false);
      enqueueSnackbar(t('month_end.reopened_ok'), { variant: 'success' });
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
    } finally {
      setGuardando(false);
    }
  };
  const exportar = () => inventarioService.cierreMensualXlsx(anio, mes, sede === '' ? undefined : sede, normalizeLanguage(i18n.language))
    .catch((err) => enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' }));

  type Columna = { k: string; label: string; dinero?: boolean; derecha?: boolean; fecha?: boolean; traducir?: string };
  const tablas: Record<Vista, { columnas: Columna[]; filas: Fila[] }> | null = datos && {
    activos: { filas: datos.activos, columnas: [
      { k: 'sede', label: t('inventory_count.site') }, { k: 'moneda', label: t('month_end.currency') },
      { k: 'inicial_cantidad', label: t('month_end.opening_qty'), derecha: true }, { k: 'inicial_valor', label: t('month_end.opening'), dinero: true },
      ...(datos.periodo_enlazado ? [{ k: 'ajuste_cantidad', label: t('month_end.prior_qty'), derecha: true }, { k: 'ajuste_valor', label: t('month_end.prior'), dinero: true }] : []),
      { k: 'altas_cantidad', label: t('month_end.additions_qty'), derecha: true }, { k: 'altas_valor', label: t('month_end.additions'), dinero: true },
      { k: 'bajas_cantidad', label: t('month_end.disposals_qty'), derecha: true }, { k: 'bajas_valor', label: t('month_end.disposals'), dinero: true },
      { k: 'final_cantidad', label: t('month_end.closing_qty'), derecha: true }, { k: 'final_valor', label: t('month_end.closing'), dinero: true },
      { k: 'final_sin_costo', label: t('month_end.no_cost'), derecha: true },
    ] },
    altas: { filas: datos.altas, columnas: [
      { k: 'codigo', label: t('assets.table.code') }, { k: 'tipo', label: t('assets.table.type') },
      { k: 'fecha_compra', label: t('assets.dialog.purchase_date'), fecha: true }, { k: 'factura', label: t('month_end.invoice') },
      { k: 'costo', label: t('assets.dialog.cost'), dinero: true },
    ] },
    bajas: { filas: datos.bajas, columnas: [
      { k: 'codigo', label: t('assets.table.code') }, { k: 'tipo', label: t('assets.table.type') },
      { k: 'fecha_baja', label: t('month_end.disposal_date'), fecha: true }, { k: 'motivo_baja', label: t('decommission.reason') },
      { k: 'costo', label: t('assets.dialog.cost'), dinero: true },
    ] },
    consumibles: { filas: datos.consumibles, columnas: [
      { k: 'nombre', label: t('consumables.field_name') }, { k: 'sede', label: t('inventory_count.site') },
      { k: 'inicial_cantidad', label: t('month_end.opening_qty'), derecha: true }, { k: 'inicial_valor', label: t('month_end.opening'), dinero: true },
      { k: 'entradas_cantidad', label: t('month_end.in_qty'), derecha: true }, { k: 'entradas_valor', label: t('month_end.in_value'), dinero: true },
      { k: 'salidas_cantidad', label: t('month_end.out_qty'), derecha: true }, { k: 'salidas_valor', label: t('month_end.out_value'), dinero: true },
      { k: 'ajustes_cantidad', label: t('month_end.adjustments'), derecha: true },
      { k: 'final_cantidad', label: t('month_end.closing_qty'), derecha: true }, { k: 'final_valor', label: t('month_end.closing'), dinero: true },
    ] },
    manuales: { filas: datos.manuales ?? [], columnas: [
      { k: 'fecha', label: t('month_end.date'), fecha: true }, { k: 'tipo', label: t('month_end.movement'), traducir: 'month_end.movements' },
      { k: 'nombre', label: t('consumables.field_name') }, { k: 'sede', label: t('inventory_count.site') },
      { k: 'cantidad', label: t('month_end.quantity'), derecha: true }, { k: 'motivo', label: t('consumables.reason') }, { k: 'usuario', label: t('month_end.recorded_by') },
    ] },
    mantenimiento: { filas: datos.mantenimiento, columnas: [
      { k: 'sede', label: t('inventory_count.site') }, { k: 'tickets', label: t('month_end.tickets'), derecha: true },
      { k: 'valor', label: t('month_end.value'), dinero: true },
    ] },
    licencias: { filas: datos.licencias, columnas: [
      { k: 'software', label: t('software.col_software') }, { k: 'cantidad', label: t('month_end.quantity'), derecha: true },
      { k: 'vencimiento', label: t('month_end.expiry'), fecha: true }, { k: 'costo', label: t('assets.dialog.cost'), dinero: true },
    ] },
  };
  const titulos: Record<Vista, string> = {
    activos: t('month_end.assets'), altas: t('month_end.additions_detail'), bajas: t('month_end.disposals_detail'),
    consumibles: t('month_end.consumables'), manuales: t('month_end.manual'), mantenimiento: t('month_end.maintenance'), licencias: t('month_end.licenses'),
  };
  const actual = tablas?.[vista];
  const aLaDerecha = (c: Columna) => !!(c.dinero || c.derecha);

  const meses = Array.from({ length: 12 }, (_, i) => i + 1);
  return (
    <Box>
      <PageHeader title={t('month_end.title')} subtitle={t('month_end.subtitle')}
        actions={<Stack direction="row" spacing={1} alignItems="center" useFlexGap flexWrap="wrap">
          {datos?.frozen && <Chip color="success" label={t('month_end.frozen', { user: datos.closed_by ?? '' })}/>}
          <Button variant={mesTerminado && !datos?.frozen && canAdminInventory ? 'outlined' : 'contained'} startIcon={<FileDownloadIcon/>} onClick={exportar} disabled={!datos}>{t('month_end.export')}</Button>
          {datos?.frozen && !datos.all_sites_close && canAdminInventory && <Button variant="outlined" color="warning" onClick={() => setReabriendo(true)}>{t('month_end.reopen')}</Button>}
          {mesTerminado && !datos?.frozen && canAdminInventory && <Button variant="contained" onClick={() => { void cerrarMes(); }} disabled={guardando}
            startIcon={guardando ? <CircularProgress size={18} color="inherit"/> : undefined}>{t('month_end.close')}</Button>}</Stack>}/>
      {!mesTerminado && canAdminInventory && <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('month_end.not_finished_help')}</Typography>}
      {datos?.all_sites_close && <Alert severity="info" sx={{ mb: 2 }}>{t('month_end.closed_for_all')}</Alert>}
      {(datos?.reopenings?.length ?? 0) > 0 && (
        <Alert severity="info" sx={{ mb: 2 }}>
          <strong>{t('month_end.reopen_history_title')}</strong>
          {datos?.reopenings?.map((r) => (
            <div key={r.reopened_at}>{t('month_end.reopen_history_item', {
              closed: formatDateTimeValue(r.closed_at, i18n.language), closedBy: r.closed_by ?? '—',
              reopened: formatDateTimeValue(r.reopened_at, i18n.language), reopenedBy: r.reopened_by ?? '—', reason: r.reason,
            })}</div>
          ))}
        </Alert>
      )}
      <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ mb: 2 }}>
        <TextField select size="small" label={t('month_end.month')} value={mes} onChange={(e) => setMes(Number(e.target.value))} sx={{ minWidth: 160 }}>
          {meses.map((m) => <MenuItem key={m} value={m}>{monthName(m, i18n.language)}</MenuItem>)}
        </TextField>
        {/* Lista de años, no un número escrito: cada tecla («2», «20», «202»…) consultaba un año que no existe. */}
        <TextField select size="small" label={t('month_end.year')} value={anio} onChange={(e) => setAnio(Number(e.target.value))} sx={{ width: 120 }}>
          {anios.map((a) => <MenuItem key={a} value={a}>{a}</MenuItem>)}
        </TextField>
        <TextField select size="small" label={t('inventory_count.site')} value={sede}
          onChange={(e) => setSede(e.target.value === '' ? '' : Number(e.target.value))} sx={{ minWidth: 200 }}>
          <MenuItem value="">{t('month_end.all_sites')}</MenuItem>
          {sedes.map((s) => <MenuItem key={s.SED_Sede} value={s.SED_Sede}>{s.SED_Nombre}</MenuItem>)}
        </TextField>
      </Stack>
      <PageTabs
        value={vista}
        onChange={setVista}
        tabs={VISTAS.map((v) => ({ value: v, label: titulos[v], count: tablas?.[v].filas.length }))}
      />
      {vista === 'manuales' && <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t('month_end.manual_help')}</Typography>}
      {vista === 'activos' && datos?.periodo_enlazado && <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>{t('month_end.linked_help', { period: datos.periodo_enlazado })}</Typography>}
      {cargando || !actual ? <Skeleton variant="rounded" height={240}/> : (
        <DataTableShell
          columns={actual.columnas.map((c) => ({ key: c.k, label: c.label, align: aLaDerecha(c) ? 'right' as const : 'left' as const }))}
          rows={actual.filas}
          emptyTitle={t('month_end.empty')}
          renderRow={(f, i) => (
            <TableRow key={i} hover>
              {actual.columnas.map((c) => (
                <TableCell key={c.k} align={aLaDerecha(c) ? 'right' : 'left'} sx={aLaDerecha(c) ? { fontVariantNumeric: 'tabular-nums' } : undefined}>
                  {c.dinero ? dinero(f[c.k], f.moneda) : c.fecha ? formatDate(f[c.k] == null ? null : String(f[c.k]), i18n.language) : c.traducir && f[c.k] != null ? t(`${c.traducir}.${f[c.k]}`) : (f[c.k] ?? '—')}
                </TableCell>
              ))}
            </TableRow>
          )}
        />
      )}
      <ReopenMonthDialog open={reabriendo} month={nombreMes} year={anio} saving={guardando}
        onCancel={() => setReabriendo(false)} onConfirm={(motivo) => { void reabrirMes(motivo); }}/>
    </Box>
  );
};

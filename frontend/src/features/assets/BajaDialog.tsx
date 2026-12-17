import { useEffect, useState } from 'react';
import { Alert, Box, Button, Checkbox, CircularProgress, DialogActions, DialogContent, DialogTitle, FormControlLabel, Stack, TextField } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { inventarioService } from '../../api/inventarioService';
import { getApiErrorCode, getApiErrorMessage, getApiErrorParams } from '../../api/errors';
import type { CatalogoItem } from '../../api/catalogoService';
import { CatalogField } from '../../components/CatalogField';
import { pideDetalle, useCatalogo } from '../../hooks/useCatalogo';
import { useSuggestion } from '../../hooks/useSuggestion';
import { SuggestionHint } from '../../components/ui';
import { destinationForReason } from '../../utils/autofill';
import { hoyLocal } from '../../utils/dates';
import { Dialog } from '../../components/ui/Dialog';
import { DateField } from '../../components/ui/DateField';

type ActivoRef = { ACT_Activo: string; ACT_Codigo_Interno: string };

const MOTIVOS_SIN_DEVOLUCION = ['PERDIDA', 'ROBO'];
/** Destinos que exigen tener el equipo: no caben en una pérdida o un robo (la API los rechaza). */
const DESTINOS_CON_EL_EQUIPO = ['DESTRUCCION', 'RECICLAJE', 'DONACION', 'VENTA', 'DEVOLUCION_PROVEEDOR', 'RESGUARDO', 'CONSUMIBLES'];

interface Props {
  /** The asset has a custodian: only loss or theft apply, which close custody without a return. */
  lostOnly?: boolean;
  open: boolean;
  activo: ActivoRef | null;
  /** Solicitud de baja para varios equipos con los mismos datos (cada uno queda pendiente de aprobación). */
  activos?: ActivoRef[];
  onClose: (changed: boolean) => void;
}

/**
 * Baja formal: motivo, destino, fecha y documento de respaldo. Es una SALIDA
 * del inventario que queda en el kardex; libera las licencias del equipo y,
 * si tiene componentes instalados, pide confirmación para retirarlos.
 */
export const BajaDialog = ({ open, activo, activos, lostOnly = false, onClose }: Props) => {
  const lote = activos && activos.length > 0 ? activos : null;
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [motivoItem, setMotivoItem] = useState<CatalogoItem | null>(null);
  const [destinoItem, setDestinoItem] = useState<CatalogoItem | null>(null);
  const motivo = motivoItem?.codigo ?? '';
  const destino = destinoItem?.codigo ?? '';
  const [fecha, setFecha] = useState(hoyLocal());
  const [documento, setDocumento] = useState('');
  // Lote con fallas: cada equipo que no se pudo dar de baja, con su motivo, hasta que la persona cierre.
  const [fallasLote, setFallasLote] = useState<{ hechos: number; fallas: { codigo: string; motivo: string }[] } | null>(null);
  const [observacion, setObservacion] = useState('');
  const [componentes, setComponentes] = useState<number | null>(null);
  const [retirar, setRetirar] = useState(false);
  const [enviando, setEnviando] = useState(false);

  useEffect(() => {
    if (!open) return;
    setMotivoItem(null);
    setDestinoItem(null);
    setFecha(hoyLocal());
    setDocumento('');
    setObservacion('');
    setComponentes(null);
    setRetirar(false);
    setFallasLote(null);
  }, [open]);

  // Destino según el motivo, solo cuando no deja dudas (pérdida o robo: no recuperado).
  const { items: destinos } = useCatalogo('destinos-baja');
  const destinoSugerido = destinos.find((d) => d.codigo === destinationForReason(motivo));
  const destinoHint = useSuggestion<string>({
    current: destino,
    empty: '',
    enabled: open,
    apply: (codigo) => setDestinoItem(destinos.find((d) => d.codigo === codigo) ?? null),
    suggestion: destinoSugerido?.codigo
      ? { value: destinoSugerido.codigo, label: destinoSugerido.nombre, reason: t('suggestions.reasons.destination_reason') }
      : null,
  });
  const requiereDetalle = pideDetalle(motivoItem) || pideDetalle(destinoItem);
  const fechaFutura = fecha > hoyLocal();
  // La API rechaza dar de baja con custodia abierta salvo por pérdida o robo: se dice antes de enviar.
  const motivoNoAdmitido = lostOnly && !!motivo && !MOTIVOS_SIN_DEVOLUCION.includes(motivo);
  const destinoNoAdmitido = MOTIVOS_SIN_DEVOLUCION.includes(motivo) && DESTINOS_CON_EL_EQUIPO.includes(destino);
  const valido = !destinoNoAdmitido && !!motivo && !!destino && !fechaFutura && !motivoNoAdmitido && (!requiereDetalle || !!observacion.trim()) && (componentes == null || retirar);

  const confirmarLote = async (lista: ActivoRef[]) => {
    if (!motivo || !destino) return;
    setEnviando(true);
    const fallidos: { codigo: string; motivo: string }[] = [];
    for (const a of lista) {
      try {
        await inventarioService.darDeBaja(a.ACT_Activo, {
          motivo, destino, fecha, documento: documento.trim() || undefined,
          observacion: observacion.trim() || undefined, retirar_componentes: retirar,
        });
      } catch (err) {
        fallidos.push({ codigo: a.ACT_Codigo_Interno, motivo: getApiErrorMessage(err, t('common.error_save')) });
      }
    }
    setEnviando(false);
    const hechos = lista.length - fallidos.length;
    if (hechos) enqueueSnackbar(t('decommission.requested_batch', { count: hechos }), { variant: 'success' });
    if (fallidos.length) setFallasLote({ hechos, fallas: fallidos });
    else onClose(hechos > 0);
  };

  const confirmar = async () => {
    if (lote) { await confirmarLote(lote); return; }
    if (!activo || !motivo || !destino) return;
    setEnviando(true);
    try {
      await inventarioService.darDeBaja(activo.ACT_Activo, {
        motivo, destino, fecha, documento: documento.trim() || undefined,
        observacion: observacion.trim() || undefined, retirar_componentes: retirar,
      });
      // Pérdida o robo con custodia abierta: se cierra al aprobar, sin devolución falsa.
      // Separación de funciones: la baja la ejecuta otro administrador de TI al aprobarla.
      enqueueSnackbar(t('decommission.requested', { code: activo.ACT_Codigo_Interno }), { variant: 'success' });
      onClose(true);
    } catch (err) {
      if (getApiErrorCode(err) === 'ASSET_HAS_COMPONENTS') {
        // Diálogo: se explica por qué no se pudo y se ofrece la solución.
        setComponentes(Number(getApiErrorParams(err)[0]) || 1);
      } else {
        enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error' });
      }
    } finally {
      setEnviando(false);
    }
  };

  return (
    <Dialog open={open} onClose={() => onClose(!!fallasLote?.hechos)} maxWidth="sm" fullWidth>
      <DialogTitle>{lote ? t('decommission.title_batch', { count: lote.length }) : lostOnly ? t('decommission.lost_title', { code: activo?.ACT_Codigo_Interno ?? '' }) : t('decommission.title', { code: activo?.ACT_Codigo_Interno ?? '' })}</DialogTitle>
      {fallasLote ? (<>
        <DialogContent>
          <Alert severity="warning">
            {t('decommission.failed_batch_title', { count: fallasLote.fallas.length })}
            <Box component="ul" sx={{ m: 0, mt: 1, pl: 2.5 }}>
              {fallasLote.fallas.map((f) => <li key={f.codigo}><strong>{f.codigo}</strong>: {f.motivo}</li>)}
            </Box>
          </Alert>
        </DialogContent>
        <DialogActions sx={{ p: 3 }}>
          <Button variant="contained" onClick={() => onClose(fallasLote.hechos > 0)}>{t('common.close')}</Button>
        </DialogActions>
      </>) : (<>
      <DialogContent>
        <Stack spacing={2} sx={{ mt: 1 }}>
          <Alert severity="warning">{t('decommission.warning')}</Alert>
          <Alert severity="info">{t('decommission.approval_note')}</Alert>
          {lostOnly && <Alert severity="info">{t('decommission.lost_note')}</Alert>}
          <CatalogField clave="motivos-baja" valueBy="codigo" required label={t('decommission.reason')}
            value={motivo || null} onChange={(_v, item) => setMotivoItem(item)}
            error={motivoNoAdmitido} helperText={motivoNoAdmitido ? t('decommission.lost_only') : undefined} />
          <Box>
            <CatalogField clave="destinos-baja" valueBy="codigo" required label={t('decommission.destination')}
              value={destino || null} onChange={(_v, item) => setDestinoItem(item)}
              error={destinoNoAdmitido} helperText={destinoNoAdmitido ? t('api_errors.DESTINATION_NEEDS_THE_ASSET') : undefined} />
            <SuggestionHint hint={destinoHint} />
          </Box>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <DateField label={t('decommission.date')} value={fecha} onChange={(e) => setFecha(e.target.value)}
              InputLabelProps={{ shrink: true }} inputProps={{ max: hoyLocal() }} fullWidth error={fechaFutura}
              helperText={fechaFutura ? t('decommission.future_date') : undefined} />
            <TextField label={t('decommission.document')} value={documento} onChange={(e) => setDocumento(e.target.value)}
              helperText={t('decommission.document_help')} inputProps={{ maxLength: 120 }} fullWidth />
          </Stack>
          <TextField label={t('decommission.note')} value={observacion} onChange={(e) => setObservacion(e.target.value)}
            multiline minRows={2} inputProps={{ maxLength: 500 }} required={requiereDetalle}
            error={requiereDetalle && !observacion.trim()}
            helperText={requiereDetalle ? t('decommission.note_required') : undefined} />
          {lote && (
            <FormControlLabel
              control={<Checkbox checked={retirar} onChange={(e) => setRetirar(e.target.checked)} />}
              label={t('decommission.remove_components_batch')} />
          )}
          {componentes != null && (
            <Alert severity="info">
              {t('decommission.has_components', { count: componentes })}
              <FormControlLabel sx={{ display: 'block', mt: 1 }}
                control={<Checkbox checked={retirar} onChange={(e) => setRetirar(e.target.checked)} />}
                label={t('decommission.remove_components')} />
            </Alert>
          )}
        </Stack>
      </DialogContent>
      <DialogActions sx={{ p: 3 }}>
        <Button color="inherit" onClick={() => onClose(false)}>{t('common.cancel')}</Button>
        <Button variant="contained" color="error" onClick={confirmar} disabled={!valido || enviando}>
          {enviando ? <CircularProgress size={22} /> : t('decommission.request')}
        </Button>
      </DialogActions>
      </>)}
    </Dialog>
  );
};

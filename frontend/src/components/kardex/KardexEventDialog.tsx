import { useEffect, useState, type ReactNode } from 'react';
import {
  Alert, Box, Button, Chip, CircularProgress, DialogActions, DialogContent, DialogTitle, Divider, List, ListItem, ListItemText, Stack, Typography,
} from '@mui/material';
import PictureAsPdfIcon from '@mui/icons-material/PictureAsPdf';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';

import { inventarioService } from '../../api/inventarioService';
import { getApiErrorMessage } from '../../api/errors';
import { movementService } from '../../features/operations/movementService';
import { usePermissions } from '../../hooks/usePermissions';
import { normalizeLanguage } from '../../types/language';
import type { KardexDetalle, KardexEvento } from '../../types/kardex';
import { formatMoney } from '../../utils/currency';
import { formatDateTimeValue } from '../../utils/dates';
import { kardexReasonText } from '../../utils/kardexDisplay';
import { storedReason } from '../../utils/storedText';
import { Dialog } from '../ui/Dialog';
import { useFilePreview } from '../file-preview/file-preview-context';
import { AttachmentsSection } from '../../features/attachments/AttachmentsSection';

const lugar = (...partes: Array<string | null | undefined>) => partes.filter(Boolean).join(' · ');

const Seccion = ({ titulo, children }: { titulo: string; children: ReactNode }) => (
  <Box component="section" aria-label={titulo}>
    <Typography variant="overline" color="text.secondary">{titulo}</Typography>
    <Box sx={{ mt: 0.5 }}>{children}</Box>
  </Box>
);

const Dato = ({ etiqueta, valor }: { etiqueta: string; valor: ReactNode }) => (
  valor === null || valor === undefined || valor === '' ? null : (
    <Typography variant="body2"><Box component="span" sx={{ color: 'text.secondary' }}>{etiqueta}: </Box>{valor}</Typography>
  )
);

interface Props {
  /** Evento a abrir; null cierra el panel. */
  evento: number | null;
  onClose: () => void;
}

/**
 * Un movimiento abierto: qué pasó, para qué, quién (y desde qué cuenta), qué implicó y sus documentos.
 * El acta se ve en el visor, sin descargar. Los montos solo llegan a quien puede verlos.
 */
export const KardexEventDialog = ({ evento, onClose }: Props) => {
  const { t, i18n } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const { canOperate, canOperateWithCode } = usePermissions();
  const { showBlob } = useFilePreview();
  const [cargado, setCargado] = useState<{ id: number; detalle: KardexDetalle | null; error: string | null } | null>(null);
  const [abriendoActa, setAbriendoActa] = useState(false);

  useEffect(() => {
    if (evento === null) return undefined;
    let vivo = true;
    inventarioService.kardexDetalle(evento)
      .then((d) => { if (vivo) setCargado({ id: evento, detalle: d, error: null }); })
      .catch((err: unknown) => { if (vivo) setCargado({ id: evento, detalle: null, error: getApiErrorMessage(err, t('common.error_loading')) }); });
    return () => { vivo = false; };
  }, [evento, t]);

  // Lo cargado vale solo para el evento abierto (al abrir otro, se muestra cargando).
  const actual = cargado && cargado.id === evento ? cargado : null;
  const detalle = actual?.detalle ?? null;
  const error = actual?.error ?? null;

  const verActa = async () => {
    if (!detalle?.acta) return;
    setAbriendoActa(true);
    try {
      const blob = await movementService.downloadActa(detalle.acta.movimiento, 'pdf', detalle.acta.tipo, undefined, normalizeLanguage(i18n.language));
      showBlob(blob, `${detalle.acta.tipo === 'entrega' ? t('handover.acta_file') : t('handover.discharge_file')}.pdf`);
    } catch (err: unknown) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_loading')), { variant: 'error' });
    } finally {
      setAbriendoActa(false);
    }
  };

  const e = detalle?.evento;
  const d = (e?.KDX_Detalle ?? {}) as Record<string, unknown>;
  const mov = detalle?.movimiento;
  const texto = (v: unknown) => (v === null || v === undefined || v === '' ? null : String(v));
  const resumen = (r: KardexEvento) => lugar(r.KDX_Referencia, r.destino_persona ?? r.origen_persona, r.destino_area ?? r.origen_area);
  const condicion = texto(d.condicion);

  return (
    <Dialog open={evento !== null} onClose={onClose} maxWidth="sm" fullWidth aria-labelledby="kardex-evento-titulo">
      <DialogTitle id="kardex-evento-titulo">
        {e ? t(`kardex.tipos.${e.KDX_Tipo}`) : t('kardex_detail.title')}
        {e && <Typography variant="body2" color="text.secondary">{formatDateTimeValue(e.KDX_Fecha, i18n.language)}</Typography>}
      </DialogTitle>
      <DialogContent dividers>
        {error && <Alert severity="error">{error}</Alert>}
        {!e && !error && <Box sx={{ display: 'grid', placeItems: 'center', py: 4 }}><CircularProgress /></Box>}
        {e && (
          <Stack spacing={2} divider={<Divider flexItem />}>
            <Seccion titulo={t('kardex_detail.what')}>
              <Dato etiqueta={t('kardex_detail.item')} valor={e.KDX_Referencia} />
              <Dato etiqueta={t('kardex.from')} valor={lugar(e.origen_persona, e.origen_area, e.origen_sede, e.origen_activo)} />
              <Dato etiqueta={t('kardex.to')} valor={lugar(e.destino_persona, e.destino_area, e.destino_sede, e.destino_activo)} />
              {('antes' in d || 'despues' in d) && (
                <Dato etiqueta={t('kardex_detail.change')} valor={`${texto(d.antes) ?? '—'} → ${texto(d.despues) ?? '—'}`} />
              )}
              {(['serie', 'hostname', 'interfaz_red', 'extension'] as const).map((campo) => {
                const cambio = d[campo] as { antes?: unknown; despues?: unknown } | null | undefined;
                return cambio && typeof cambio === 'object' ? (
                  <Dato key={campo} etiqueta={t(`kardex_detail.${campo}`)} valor={`${texto(cambio.antes) ?? '—'} → ${texto(cambio.despues) ?? '—'}`} />
                ) : null;
              })}
              <Dato etiqueta={t('kardex_detail.swapped_with')} valor={texto(d.intercambio_con)} />
              {e.KDX_Cantidad != null && <Dato etiqueta={t('kardex_detail.quantity')} valor={e.KDX_Cantidad} />}
              {e.KDX_Costo != null && <Dato etiqueta={t('kardex_detail.cost')} valor={formatMoney(e.KDX_Costo, e.KDX_Moneda ?? undefined, i18n.language)} />}
            </Seccion>

            <Seccion titulo={t('kardex_detail.why')}>
              {/* El motivo es siempre el del propio evento; el movimiento puede ser otro (una devolución cierra una asignación). */}
              <Dato etiqueta={t('kardex_detail.reason')} valor={kardexReasonText({ motivo: storedReason(t, e.KDX_Motivo), documentType: e.KDX_Documento_Tipo,
                documentRef: e.KDX_Documento_Ref }, (type) => t(`kardex.documentos.${type}`, { defaultValue: type }))} />
              {mov && e.KDX_Tipo !== 'DEVOLUCION' && (
                <>
                  <Dato etiqueta={t('kardex_detail.reason_detail')} valor={mov.motivo_detalle} />
                  <Dato etiqueta={t('kardex_detail.note')} valor={mov.observacion} />
                </>
              )}
              {mov && e.KDX_Tipo === 'DEVOLUCION' && (
                <Dato etiqueta={t('kardex_detail.closed_assignment')}
                  valor={mov.fecha_asignacion ? formatDateTimeValue(mov.fecha_asignacion, i18n.language) : null} />
              )}
              <Dato etiqueta={t('kardex_detail.expected_return')} valor={mov?.devolucion_prevista} />
              {condicion && <Dato etiqueta={t('kardex_detail.condition')} valor={t(`kardex_detail.conditions.${condicion}`, { defaultValue: condicion })} />}
              {d.en_reparacion === true && <Chip size="small" color="warning" label={t('kardex_detail.sent_to_repair')} sx={{ mt: 0.5 }} />}
              {!mov && !e.KDX_Motivo && <Typography variant="body2" color="text.secondary">{t('kardex_detail.no_reason')}</Typography>}
            </Seccion>

            <Seccion titulo={t('kardex_detail.who')}>
              <Typography variant="body2" sx={{ fontWeight: 600 }}>{e.usuario ?? t('kardex_detail.system')}</Typography>
              {detalle?.autorizado_desde && (
                <Typography variant="body2" color="text.secondary">
                  {t('kardex_detail.from_account', { cuenta: detalle.autorizado_desde.cuenta, nombre: detalle.autorizado_desde.nombre ?? detalle.autorizado_desde.cuenta })}
                </Typography>
              )}
            </Seccion>

            <Seccion titulo={t('kardex_detail.implied')}>
              {(detalle?.relacionados.length ?? 0) === 0 ? (
                <Typography variant="body2" color="text.secondary">{t('kardex_detail.nothing_else')}</Typography>
              ) : (
                <List dense disablePadding>
                  {detalle?.relacionados.map((r) => (
                    <ListItem key={r.KDX_Evento} disableGutters sx={{ py: 0 }}>
                      <ListItemText primary={t(`kardex.tipos.${r.KDX_Tipo}`)} secondary={resumen(r) || storedReason(t, r.KDX_Motivo) || undefined}
                        slotProps={{ primary: { variant: 'body2' } }} />
                    </ListItem>
                  ))}
                </List>
              )}
            </Seccion>

            <Seccion titulo={t('kardex_detail.documents')}>
              {detalle?.acta && canOperate && (
                <Button variant="outlined" size="small" sx={{ mb: 1.5 }} startIcon={abriendoActa ? <CircularProgress size={16} /> : <PictureAsPdfIcon />}
                  disabled={abriendoActa} onClick={() => { void verActa(); }}>
                  {t(detalle.acta.tipo === 'entrega' ? 'kardex_detail.view_handover' : 'kardex_detail.view_discharge')}
                </Button>
              )}
              {/* Evidencias del movimiento: fotos del equipo, acta firmada escaneada, reporte técnico. */}
              {evento !== null && <AttachmentsSection owner={{ kind: 'eventos', id: evento }} canUpload={canOperateWithCode} compact />}
            </Seccion>
          </Stack>
        )}
      </DialogContent>
      <DialogActions>
        <Button onClick={onClose}>{t('common.close')}</Button>
      </DialogActions>
    </Dialog>
  );
};

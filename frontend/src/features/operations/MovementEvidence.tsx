import { useEffect, useState } from 'react';
import { Box, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { inventarioService } from '../../api/inventarioService';
import { usePermissions } from '../../hooks/usePermissions';
import { AttachmentsSection } from '../attachments/AttachmentsSection';

type MovementKind = 'ASIGNACION' | 'PRESTAMO' | 'DEVOLUCION' | 'TRANSFERENCIA';

interface Props {
  /** Movimiento recién registrado (el de la entrega o el que se cerró con la devolución). */
  movimiento: string;
  tipo: MovementKind;
  /** Código del equipo, cuando la operación tuvo varios (devolución en lote). */
  etiqueta?: string;
}

/**
 * Evidencias de la operación recién hecha: la foto del equipo al entregarlo o al recibirlo, el acta firmada
 * escaneada. Quedan en el evento del kardex y se ven después en el detalle del movimiento (Trazabilidad).
 * Es opcional: si el evento no se encuentra, la sección no se muestra.
 */
export const MovementEvidence = ({ movimiento, tipo, etiqueta }: Props) => {
  const { t } = useTranslation();
  const { canOperateWithCode } = usePermissions();
  const [evento, setEvento] = useState<{ clave: string; id: number | null } | null>(null);
  const clave = `${movimiento}:${tipo}`;

  useEffect(() => {
    let vivo = true;
    inventarioService.eventoDeMovimiento(movimiento, tipo)
      .then((id) => { if (vivo) setEvento({ clave, id }); })
      .catch(() => { if (vivo) setEvento({ clave, id: null }); });
    return () => { vivo = false; };
  }, [movimiento, tipo, clave]);

  const id = evento?.clave === clave ? evento.id : null;
  if (id === null || !canOperateWithCode) return null;
  return (
    <Box component="section" aria-label={etiqueta ? `${t('attachments.evidence_title')} · ${etiqueta}` : t('attachments.evidence_title')} sx={{ mt: 2 }}>
      <Typography variant="subtitle2">{t('attachments.evidence_title')}{etiqueta ? ` · ${etiqueta}` : ''}</Typography>
      <Typography variant="body2" color="text.secondary" sx={{ mb: 1 }}>{t('attachments.evidence_hint')}</Typography>
      <AttachmentsSection owner={{ kind: 'eventos', id }} canUpload compact />
    </Box>
  );
};

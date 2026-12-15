import { useEffect, useState } from 'react';
import { Autocomplete, Box, Button, Chip, CircularProgress, DialogActions, DialogContent, DialogTitle, FormControlLabel, Radio, RadioGroup, Stack, TextField, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import type { CatalogoItem } from '../../api/catalogoService';
import { CatalogField } from '../../components/CatalogField';
import { pideDetalle } from '../../hooks/useCatalogo';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { productividadService, type ResultadoLote } from '../../api/productividadService';
import type { Activo } from '../../types/inventory';
import type { Area } from '../../types/geo';
import { movementService } from './movementService';
import { EntregaResultado } from './EntregaResultado';
import { Dialog } from '../../components/ui/Dialog';
import { useInstalledSoftware } from './useInstalledSoftware';
import { ReturnSoftwareBatchChoice } from './ReturnSoftwareSection';
import { MovementEvidence } from './MovementEvidence';


interface Props {
  open: boolean;
  activos: Activo[];
  onClose: (changed: boolean) => void;
}

/** Devolución a bodega de varios equipos a la vez (todo o nada) con una sola hoja de descargo. */
export const DevolucionLoteDialog = ({ open, activos, onClose }: Props) => {
  const { t } = useTranslation();
  const { enqueueSnackbar } = useSnackbar();
  const [areas, setAreas] = useState<Area[]>([]);
  const [area, setArea] = useState<Area | null>(null);
  const [motivo, setMotivo] = useState<CatalogoItem | null>(null);
  const [detalle, setDetalle] = useState('');
  const [condicion, setCondicion] = useState<'BUENO' | 'CON_DANO'>('BUENO');
  const [enviando, setEnviando] = useState(false);
  const [resultado, setResultado] = useState<ResultadoLote | null>(null);
  // Software de los equipos: si tienen, se pregunta una vez qué hacer (sin respuesta por defecto).
  const software = useInstalledSoftware(activos, open);
  const [decision, setDecision] = useState<'LIBERAR' | 'CONSERVAR' | null>(null);
  const faltaDecision = software.loading || software.error || (software.items.length > 0 && decision === null);

  // Las sedes de los equipos elegidos, como clave estable: recargar la lista en vivo no reinicia el formulario.
  const sedesElegidas = [...new Set(activos.map((x) => (x as { SED_Sede?: number | null }).SED_Sede).filter((s): s is number => s != null))]
    .sort((a, b) => a - b).join(',');

  useEffect(() => {
    if (!open) return;
    setResultado(null); setMotivo(null); setDetalle(''); setArea(null); setCondicion('BUENO'); setDecision(null);
    movementService.getAreas().then((a) => {
      // Si hay una sola bodega para los equipos elegidos, se propone (se puede cambiar).
      const sedes = new Set(sedesElegidas ? sedesElegidas.split(',').map(Number) : []);
      // Solo bodegas: lo devuelto vuelve a una. Con equipos de varias sedes no se elige: cada uno va a la de su sede.
      const bodegas = (a as (Area & { tipo_area?: string; SED_Sede?: number | null })[])
        .filter((x) => x.tipo_area === 'BODEGA' && sedes.size <= 1 && (sedes.size === 0 || (x.SED_Sede != null && sedes.has(x.SED_Sede))));
      setAreas(bodegas);
      if (bodegas.length === 1) setArea(bodegas[0]);
    }).catch(() => {
      // Sin la lista se puede devolver igual: sin elegir, el equipo vuelve a la bodega de su sede.
      setAreas([]);
      enqueueSnackbar(t('returns.storage_list_failed'), { variant: 'warning' });
    });
  }, [open, sedesElegidas, enqueueSnackbar, t]);

  const enviar = async () => {
    setEnviando(true);
    try {
      setResultado(await productividadService.devolucionLote({
        activos: activos.map((a) => a.ACT_Activo), MMO_Motivo: motivo?.id ?? null, MOV_Motivo_Detalle: detalle.trim() || null,
        ARE_Area_Destino: area?.ARE_Area ?? null, condicion, liberar_software: decision === 'LIBERAR',
      }));
    } catch (err) {
      enqueueSnackbar(getApiErrorMessage(err, t('common.error_save')), { variant: 'error', autoHideDuration: 8000 });
    } finally {
      setEnviando(false);
    }
  };

  return (
    <Dialog open={open} onClose={() => onClose(!!resultado)} maxWidth="sm" fullWidth>
      <DialogTitle sx={{ fontWeight: 700 }}>{t('returns_batch.title', { count: activos.length })}</DialogTitle>
      <DialogContent dividers>
        {resultado ? (
          <EntregaResultado resultado={resultado} tipoActa="descargo"
            mensaje={[t('returns_batch.done', { count: resultado.total }),
              (resultado.licencias_liberadas ?? 0) > 0 ? t('returns.software.done_released', { count: resultado.licencias_liberadas }) : null,
              software.items.length > (resultado.licencias_liberadas ?? 0)
                ? t('returns.software.done_kept', { count: software.items.length - (resultado.licencias_liberadas ?? 0) }) : null]
              .filter(Boolean).join(' ')} />
        ) : null}
        {/* Al terminar: foto del equipo recibido o acta firmada, por equipo (en el escáner, con el código del operador). */}
        {resultado && resultado.items.map((it) => (
          <MovementEvidence key={it.MOV_Movimiento} movimiento={it.MOV_Movimiento} tipo="DEVOLUCION"
            etiqueta={resultado.items.length > 1 ? it.codigo : undefined} />
        ))}
        {resultado ? null : (
          <Stack spacing={2}>
            <Box>
              <Stack direction="row" useFlexGap flexWrap="wrap" gap={0.5}>
                {activos.map((a) => <Chip key={a.ACT_Activo} size="small" label={a.ACT_Codigo_Interno} />)}
              </Stack>
            </Box>
            <CatalogField clave="motivos-movimiento" aplicaA="DEVOLUCION" label={t('movement_reason.reason')} required
              value={motivo?.id ?? null} onChange={(_v, item) => setMotivo(item)} />
            <TextField label={t('movement_reason.note')} value={detalle} onChange={(e) => setDetalle(e.target.value)}
              inputProps={{ maxLength: 200 }} helperText={pideDetalle(motivo) ? t('returns.detail_required') : undefined}
              error={pideDetalle(motivo) && !detalle.trim()} />
            <Autocomplete options={areas} value={area} onChange={(_, v) => setArea(v)}
              getOptionLabel={(a) => a.ARE_Nombre} isOptionEqualToValue={(a, b) => a.ARE_Area === b.ARE_Area}
              renderInput={(p) => <TextField {...p} label={t('returns.storage_area')} helperText={t('returns.storage_area_help')} />} />
            <Box>
              <Typography variant="body2" gutterBottom>{t('returns.condition')}</Typography>
              <RadioGroup row value={condicion} onChange={(e) => setCondicion(e.target.value as 'BUENO' | 'CON_DANO')}>
                <FormControlLabel value="BUENO" control={<Radio />} label={t('returns.condition_ok')} />
                <FormControlLabel value="CON_DANO" control={<Radio />} label={t('returns.condition_damaged')} />
              </RadioGroup>
            </Box>
            <ReturnSoftwareBatchChoice items={software.items} loading={software.loading} error={software.error} onRetry={software.retry}
              value={decision} onChange={setDecision} />
            <Typography variant="caption" color="text.secondary">{t('returns_batch.all_or_nothing')}</Typography>
          </Stack>
        )}
      </DialogContent>
      <DialogActions sx={{ px: 3, py: 2 }}>
        {resultado ? (
          <Button variant="contained" onClick={() => onClose(true)}>{t('common.close')}</Button>
        ) : (
          <>
            <Button color="inherit" onClick={() => onClose(false)}>{t('common.cancel')}</Button>
            <Button variant="contained" onClick={enviar} disabled={enviando || !motivo || (pideDetalle(motivo) && !detalle.trim()) || faltaDecision}
              startIcon={enviando ? <CircularProgress size={16} color="inherit" /> : undefined}>
              {t('returns_batch.submit', { count: activos.length })}
            </Button>
          </>
        )}
      </DialogActions>
    </Dialog>
  );
};

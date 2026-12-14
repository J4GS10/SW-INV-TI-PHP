import { useCallback, useEffect, useRef, useState } from 'react';
import { Box, Button, ButtonBase, Chip, CircularProgress, IconButton, Link, List, ListItem, ListItemText, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, Tooltip, Typography } from '@mui/material';
import UploadFileIcon from '@mui/icons-material/UploadFile';
import PhotoCameraIcon from '@mui/icons-material/PhotoCamera';
import DownloadIcon from '@mui/icons-material/Download';
import VisibilityIcon from '@mui/icons-material/VisibilityOutlined';
import { useFilePreview } from '../../components/file-preview/file-preview-context';
import { formatBytes, previewKind } from '../../components/file-preview/filePreview';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import { useTranslation } from 'react-i18next';
import { CatalogField } from '../../components/CatalogField';
import { useCatalogLabel } from '../../hooks/useCatalogo';
import { EmptyState } from '../../components/ui';
import { useConfirm } from '../../components/confirm-context';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { usePermissions } from '../../hooks/usePermissions';
import { formatDate } from '../../utils/dates';
import { attachmentService, type Adjunto, type AttachmentOwner } from './attachmentService';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { useLatestRequest } from '../../hooks/useLatestRequest';
// Mismos límites que el servidor: se avisa antes de subir.
const MAX_MB = 10;
const ACCEPT = '.pdf,.png,.jpg,.jpeg,.webp,.docx,.xlsx,.csv,.txt';
/** Pantalla táctil (teléfono o tableta): se ofrece tomar la foto con la cámara. */
const esTactil = () => typeof window !== 'undefined' && !!window.matchMedia?.('(pointer: coarse)').matches;
interface Props {
    owner: AttachmentOwner;
    /** Quién sube; por defecto, los operativos. El escáner sube con el código del operador. */
    canUpload?: boolean;
    /** Lista corta, para un diálogo o el teléfono. */
    compact?: boolean;
}
const esImagen = (a: Adjunto) => previewKind(a.ADJ_Nombre_Original, a.ADJ_Tipo_MIME) === 'image';
/** Miniatura de una foto (se descarga autenticada como blob); un clic la abre en el visor. */
const Miniatura = ({ adjunto, onOpen }: { adjunto: Adjunto; onOpen: () => void }) => {
    const { t } = useTranslation();
    const [url, setUrl] = useState<string | null>(null);
    const id = adjunto.ADJ_Adjunto;
    useEffect(() => {
        let vivo = true;
        let creada: string | null = null;
        attachmentService.objectUrl(id).then((u) => {
            creada = u;
            if (vivo) setUrl(u);
            else URL.revokeObjectURL(u);
        }).catch(() => undefined);
        return () => { vivo = false; if (creada) URL.revokeObjectURL(creada); };
    }, [id]);
    if (!url) return <Box sx={{ width: 40, height: 40, borderRadius: 1, bgcolor: 'action.hover', flexShrink: 0 }}/>;
    return (<ButtonBase onClick={onOpen} aria-label={t('attachments.open_image', { name: adjunto.ADJ_Nombre_Original })} sx={{ borderRadius: 1, flexShrink: 0 }}>
        <Box component="img" src={url} alt={adjunto.ADJ_Nombre_Original} sx={{ width: 40, height: 40, objectFit: 'cover', borderRadius: 1, border: 1, borderColor: 'divider' }}/>
      </ButtonBase>);
};
export const AttachmentsSection = ({ owner, canUpload, compact = false }: Props) => {
    const { t, i18n } = useTranslation();
    const confirm = useConfirm();
    const { canOperate, canAdminInventory } = usePermissions();
    const { enqueueSnackbar } = useSnackbar();
    const fileRef = useRef<HTMLInputElement>(null);
    const cameraRef = useRef<HTMLInputElement>(null);
    // Subir: operativos (o quien diga la pantalla). Eliminar: administradores.
    const puedeSubir = canUpload ?? canOperate;
    const [items, setItems] = useState<Adjunto[]>([]);
    const [loading, setLoading] = useState(false);
    // Categoría = código del catálogo de tipos de evidencia (factura, foto, acta…). La evidencia de un movimiento suele ser una foto.
    const [categoria, setCategoria] = useState(owner.kind === 'eventos' ? 'foto' : 'otro');
    const etiquetaCategoria = useCatalogLabel('tipos-evidencia');
    const [uploading, setUploading] = useState(false);
    const [tactil] = useState(esTactil);
    const { preview } = useFilePreview();
    const { kind, id } = owner;
    // El visor recorre todos los archivos con las flechas, empezando por el elegido.
    const ver = (i: number) => preview(items.map((a) => ({
        name: a.ADJ_Nombre_Original, mime: a.ADJ_Tipo_MIME,
        subtitle: [etiquetaCategoria(a.ADJ_Categoria), formatBytes(a.ADJ_Tamano_Bytes), formatDate(a.ADJ_Fecha_Subida, i18n.language)].join(' · '),
        load: () => attachmentService.blob(a.ADJ_Adjunto),
    })), i);
    const latest = useLatestRequest();
    const load = useCallback(async () => {
        const isLatest = latest();
        setLoading(true);
        try {
            const items = await attachmentService.list({ kind, id } as AttachmentOwner);
            // Al pasar a otro registro, los adjuntos del anterior no reemplazan a los del nuevo.
            if (isLatest())
                setItems(items);
        }
        catch {
            if (isLatest())
                enqueueSnackbar(t('common.error_loading'), { variant: 'error' });
        }
        finally {
            if (isLatest())
                setLoading(false);
        }
    }, [kind, id, enqueueSnackbar, latest, t]);
    useEffect(() => { load(); }, [load]);
    useLiveRefresh(load, { resources: ['adjuntos'] });
    const limpiar = () => {
        if (fileRef.current) fileRef.current.value = '';
        if (cameraRef.current) cameraRef.current.value = '';
    };
    const handleFile = async (e: React.ChangeEvent<HTMLInputElement>, desdeCamara = false) => {
        const file = e.target.files?.[0];
        if (!file)
            return;
        const ext = `.${file.name.split('.').pop()?.toLowerCase() ?? ''}`;
        // La cámara de algunos teléfonos guarda HEIC: se rechaza con el mismo aviso que el servidor.
        if (!ACCEPT.split(',').includes(ext)) {
            enqueueSnackbar(t('attachments.err_type'), { variant: 'warning' });
            limpiar();
            return;
        }
        if (file.size > MAX_MB * 1024 * 1024) {
            enqueueSnackbar(t('attachments.err_size_max', { max: MAX_MB }), { variant: 'warning' });
            limpiar();
            return;
        }
        setUploading(true);
        try {
            await attachmentService.upload(owner, file, desdeCamara ? 'foto' : categoria);
            enqueueSnackbar(t('attachments.uploaded'), { variant: 'success' });
            await load();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
        finally {
            setUploading(false);
            limpiar();
        }
    };
    const handleDelete = async (adjunto: string) => {
        if (!(await confirm({ message: t('common.confirm_delete'), destructive: true, confirmText: t('common.delete') })))
            return;
        try {
            await attachmentService.remove(adjunto);
            enqueueSnackbar(t('attachments.deleted'), { variant: 'success' });
            await load();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
    };
    const acciones = (a: Adjunto, i: number) => (<>
        <Tooltip title={t('file_preview.view') as string}>
          <IconButton size="small" color="primary" onClick={() => ver(i)} aria-label={t('file_preview.view_of', { name: a.ADJ_Nombre_Original })}>
            <VisibilityIcon fontSize="small"/>
          </IconButton>
        </Tooltip>
        <Tooltip title={t('attachments.download') as string}>
          <IconButton size="small" color="primary" onClick={() => attachmentService.download(a)} aria-label={t('attachments.download')}>
            <DownloadIcon fontSize="small"/>
          </IconButton>
        </Tooltip>
        {canAdminInventory && (<Tooltip title={t('common.delete') as string}>
          <IconButton size="small" color="error" onClick={() => handleDelete(a.ADJ_Adjunto)} aria-label={t('common.delete')}>
            <DeleteIcon fontSize="small"/>
          </IconButton>
        </Tooltip>)}
      </>);
    return (<Box>
      {puedeSubir && (<Stack direction="row" spacing={compact ? 1 : 2} alignItems="center" useFlexGap sx={{ mb: compact ? 1 : 2, flexWrap: 'wrap' }}>
        <Box sx={{ minWidth: compact ? 160 : 200, flex: compact ? '1 1 160px' : undefined }}>
          <CatalogField size="small" clave="tipos-evidencia" valueBy="codigo" label={t('attachments.category')}
            value={categoria} onChange={(v) => setCategoria((v as string | null) ?? 'otro')}/>
        </Box>
        <input ref={fileRef} type="file" hidden accept={ACCEPT} onChange={(e) => { void handleFile(e); }} data-testid="attachment-input"/>
        <input ref={cameraRef} type="file" hidden accept="image/*" capture="environment" onChange={(e) => { void handleFile(e, true); }}/>
        {tactil && (<Button variant="contained" startIcon={uploading ? <CircularProgress size={18}/> : <PhotoCameraIcon />} onClick={() => cameraRef.current?.click()} disabled={uploading}>
          {t('attachments.take_photo')}
        </Button>)}
        <Button variant={tactil ? 'outlined' : 'contained'} startIcon={uploading && !tactil ? <CircularProgress size={18}/> : <UploadFileIcon />} onClick={() => fileRef.current?.click()} disabled={uploading}>
          {t('attachments.upload')}
        </Button>
        {!compact && (<Typography variant="caption" color="text.secondary">
          {t('attachments.hint')}
        </Typography>)}
      </Stack>)}

      {loading && items.length === 0 ? (<Box display="flex" justifyContent="center" py={compact ? 1 : 3}><CircularProgress size={compact ? 24 : 40}/></Box>)
        : items.length === 0 ? (compact
            ? <Typography variant="body2" color="text.secondary">{t(owner.kind === 'eventos' ? 'attachments.no_evidence' : 'attachments.empty')}</Typography>
            : <EmptyState compact title={t('attachments.empty')}/>)
        : compact ? (<List dense disablePadding>
            {items.map((a, i) => (<ListItem key={a.ADJ_Adjunto} disableGutters secondaryAction={<Box sx={{ whiteSpace: 'nowrap' }}>{acciones(a, i)}</Box>}
                sx={{ pr: canAdminInventory ? 15 : 10, gap: 1.5 }}>
                {esImagen(a) && <Miniatura adjunto={a} onOpen={() => ver(i)}/>}
                <ListItemText
                  primary={<Link component="button" type="button" underline="hover" onClick={() => ver(i)} sx={{ textAlign: 'left', overflowWrap: 'anywhere' }}>{a.ADJ_Nombre_Original}</Link>}
                  secondary={[etiquetaCategoria(a.ADJ_Categoria), formatBytes(a.ADJ_Tamano_Bytes), formatDate(a.ADJ_Fecha_Subida, i18n.language)].join(' · ')}/>
              </ListItem>))}
          </List>)
        : (<TableContainer>
          <Table size="small">
            <TableHead>
              <TableRow>
                <TableCell>{t('attachments.name')}</TableCell>
                <TableCell>{t('attachments.category')}</TableCell>
                <TableCell>{t('attachments.size')}</TableCell>
                <TableCell>{t('attachments.date')}</TableCell>
                <TableCell align="right">{t('common.actions')}</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {items.map((a, i) => (<TableRow key={a.ADJ_Adjunto} hover>
                  <TableCell>
                    <Stack direction="row" spacing={1.5} alignItems="center">
                      {esImagen(a) && <Miniatura adjunto={a} onOpen={() => ver(i)}/>}
                      <Link component="button" type="button" underline="hover" onClick={() => ver(i)} sx={{ textAlign: 'left', overflowWrap: 'anywhere' }}>
                        {a.ADJ_Nombre_Original}
                      </Link>
                    </Stack>
                  </TableCell>
                  <TableCell><Chip size="small" label={etiquetaCategoria(a.ADJ_Categoria)}/></TableCell>
                  <TableCell>{formatBytes(a.ADJ_Tamano_Bytes)}</TableCell>
                  <TableCell>{formatDate(a.ADJ_Fecha_Subida, i18n.language)}</TableCell>
                  <TableCell align="right" sx={{ whiteSpace: 'nowrap' }}>{acciones(a, i)}</TableCell>
                </TableRow>))}
            </TableBody>
          </Table>
        </TableContainer>)}
    </Box>);
};

import { useState } from 'react';
import { Box, Button, CircularProgress, Typography } from '@mui/material';
import AssignmentIndIcon from '@mui/icons-material/AssignmentInd';
import AssignmentReturnIcon from '@mui/icons-material/AssignmentReturn';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import EditNoteIcon from '@mui/icons-material/EditNote';
import FileDownloadIcon from '@mui/icons-material/FileDownload';
import QrCodeScannerIcon from '@mui/icons-material/QrCodeScanner';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { useFilePreview } from '../../components/file-preview/file-preview-context';
import { useWorkspace } from '../../context/workspace-context';
import { usePermissions } from '../../hooks/usePermissions';
import type { Activo } from '../../types/inventory';
import { normalizeLanguage } from '../../types/language';
import { assetService } from './assetService';

/** Most labels one PDF prints (the API refuses more). */
const MAX_LABELS = 200;

interface Props {
    /** Selected assets, across pages. */
    selection: Map<string, Activo>;
    /** Columns of the selection CSV, as the table shows them. */
    describe: (asset: Activo) => { type: string; brand: string; model: string; status: string };
    isAssigned: (asset: Activo) => boolean;
    onClear: () => void;
    /** After a bulk operation: clear the selection and reload the list. */
    onDone: () => void;
    onBatchEdit: (assets: Activo[]) => void;
    onBatchDecommission: (assets: Activo[]) => void;
}

/** What can be done with the selected assets at once: hand over, return, labels, export, edit, decommission. */
export const AssetsBulkToolbar = ({ selection, describe, isAssigned, onClear, onDone, onBatchEdit, onBatchDecommission }: Props) => {
    const { t, i18n } = useTranslation();
    const { enqueueSnackbar } = useSnackbar();
    const { showBlob } = useFilePreview();
    const { abrirEntrega, abrirDevolucion } = useWorkspace();
    const { canOperate, canAdminInventory, canExportFinance: canExport } = usePermissions();
    const [downloadingLabels, setDownloadingLabels] = useState(false);
    const assets = [...selection.values()];
    const count = selection.size;

    const downloadLabels = async () => {
        const ids = [...selection.keys()];
        if (ids.length > MAX_LABELS) {
            enqueueSnackbar(t('assets.labels.too_many_selected'), { variant: 'warning' });
            return;
        }
        setDownloadingLabels(true);
        try {
            const blob = await assetService.downloadLabels({ activos_ids: ids }, normalizeLanguage(i18n.resolvedLanguage));
            showBlob(blob, `etiquetas-activos-${ids.length}.pdf`);
            enqueueSnackbar(t('assets.labels.downloaded'), { variant: 'success' });
        } catch (error: unknown) {
            enqueueSnackbar(getApiErrorMessage(error, t('common.error_generic')), { variant: 'error' });
        } finally {
            setDownloadingLabels(false);
        }
    };

    const returnSelected = () => {
        const assigned = assets.filter(isAssigned);
        if (assigned.length === 0) {
            enqueueSnackbar(t('bulk.none_assigned'), { variant: 'info' });
            return;
        }
        abrirDevolucion({ activos: assigned, onDone });
    };

    const exportSelected = () => {
        const cell = (v: string | null | undefined) => `"${String(v ?? '').replace(/"/g, '""')}"`;
        const rows = [
            [t('assets.table.code'), t('assets.table.type'), t('assets.dialog.brand'), t('assets.dialog.model'),
                t('assets.table.serial'), t('assets.table.host'), t('assets.table.status')],
            ...assets.map((a) => {
                const d = describe(a);
                return [a.ACT_Codigo_Interno, d.type, d.brand, d.model, a.ACT_Serie_Fabricante, a.ACT_Hostname ?? '', d.status];
            }),
        ];
        // BOM: Excel opens the accents correctly.
        const csv = '﻿' + rows.map((r) => r.map(cell).join(',')).join('\r\n');
        showBlob(new Blob([csv], { type: 'text/csv;charset=utf-8' }), `activos-seleccion-${count}.csv`);
    };

    return (
        <Box sx={{ display: 'flex', alignItems: 'center', gap: 1, flexWrap: 'wrap' }}>
            <Typography variant="body2" sx={{ fontWeight: 700, mr: 'auto' }}>
                {t('assets.labels.selected_count', { count })}
            </Typography>
            <Button size="small" onClick={onClear}>{t('assets.labels.clear_selection')}</Button>
            {canOperate && (
                <Button size="small" variant="contained" startIcon={<AssignmentIndIcon />} onClick={() => abrirEntrega({ activos: assets, onDone })}>
                    {t('bulk.handover', { count })}
                </Button>
            )}
            {canOperate && (
                <Button size="small" variant="outlined" startIcon={<AssignmentReturnIcon />} onClick={returnSelected}>
                    {t('bulk.return')}
                </Button>
            )}
            {canOperate && (
                <Button size="small" variant="outlined" onClick={() => void downloadLabels()} disabled={downloadingLabels}
                    startIcon={downloadingLabels ? <CircularProgress size={16} color="inherit" /> : <QrCodeScannerIcon />}>
                    {t('bulk.labels')}
                </Button>
            )}
            {canExport && (
                <Button size="small" variant="outlined" startIcon={<FileDownloadIcon />} onClick={exportSelected}>
                    {t('bulk.export')}
                </Button>
            )}
            {canAdminInventory && (
                <Button size="small" variant="outlined" startIcon={<EditNoteIcon />} onClick={() => onBatchEdit(assets)}>
                    {t('bulk.edit')}
                </Button>
            )}
            {canAdminInventory && (
                <Button size="small" color="error" startIcon={<DeleteOutlineIcon />} onClick={() => onBatchDecommission(assets)}>
                    {t('bulk.decommission')}
                </Button>
            )}
        </Box>
    );
};

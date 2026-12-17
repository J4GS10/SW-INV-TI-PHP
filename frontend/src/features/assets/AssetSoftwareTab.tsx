import { useEffect, useState } from 'react';
import { Box, Button, Chip, CircularProgress, DialogActions, DialogContent, DialogTitle, IconButton, MenuItem, Stack, Table, TableBody, TableCell, TableContainer, TableHead, TableRow, TextField, Tooltip, Typography } from '@mui/material';
import AddIcon from '@mui/icons-material/Add';
import AppsIcon from '@mui/icons-material/Apps';
import DeleteIcon from '@mui/icons-material/DeleteOutline';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import client from '../../api/axios';
import { getApiErrorMessage } from '../../api/errors';
import { EmptyState, SectionCard } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { useCatalogo } from '../../hooks/useCatalogo';
import { usePermissions } from '../../hooks/usePermissions';
import { formatDate, hoyLocal } from '../../utils/dates';
import { assetService, type InstalacionDetalle } from './assetService';

interface SoftwareItem {
    SOF_Software: number;
    SOF_Nombre: string;
    SOF_Version: string | null;
    SOF_Fabricante: string;
}

interface LicenciaItem {
    LIC_Licencia: number;
    FCO_Forma_Conteo?: number | null;
    LIC_Cantidad_Total: number;
    LIC_Cantidad_Usada: number;
    LIC_Fecha_Vencimiento: string | null;
}

const UNINSTALL_REASONS = ['liberar', 'vencida', 'no_requerida', 'reinstalacion', 'cambio_equipo'];

interface Props {
    assetId: string;
    /** Licences installed on the asset (the dialog loads them with its history). */
    installs: InstalacionDetalle[];
    loading: boolean;
    /** After installing or uninstalling: reload the asset and whoever shows it. */
    onChanged: () => void;
}

/** Software installed on the asset: install a licence (per device, concurrent or site) and uninstall with a reason. */
export const AssetSoftwareTab = ({ assetId, installs, loading, onChanged }: Props) => {
    const { t, i18n } = useTranslation();
    const { enqueueSnackbar } = useSnackbar();
    const { canOperate } = usePermissions();
    // Only per-device, concurrent or site licences go to a device.
    const { items: countingForms } = useCatalogo('formas-conteo');
    const formCode = (id?: number | null) => countingForms.find((f) => f.id === id)?.codigo;
    const [adding, setAdding] = useState(false);
    const [software, setSoftware] = useState<SoftwareItem[]>([]);
    const [licences, setLicences] = useState<LicenciaItem[]>([]);
    const [softwareSel, setSoftwareSel] = useState<number | ''>('');
    const [licenceSel, setLicenceSel] = useState<number | ''>('');
    const [submitting, setSubmitting] = useState(false);
    const [uninstalling, setUninstalling] = useState<number | null>(null);
    const [reason, setReason] = useState('');

    useEffect(() => {
        if (canOperate)
            client.get<SoftwareItem[]>('/soft/software').then((r) => setSoftware(r.data)).catch(() => setSoftware([]));
    }, [canOperate]);

    useEffect(() => {
        setLicenceSel('');
        if (!softwareSel) {
            setLicences([]);
            return;
        }
        client.get<LicenciaItem[]>(`/soft/licencias?software_id=${softwareSel}`).then((r) => {
            const used = new Set(installs.map((i) => i.LIC_Licencia));
            setLicences(r.data.filter((l) => !used.has(l.LIC_Licencia) && formCode(l.FCO_Forma_Conteo) !== 'PERSONA'));
        }).catch(() => setLicences([]));
        // eslint-disable-next-line react-hooks/exhaustive-deps -- catalog forms do not reset the selection
    }, [softwareSel, installs]);

    const install = async () => {
        if (!licenceSel)
            return;
        setSubmitting(true);
        try {
            // Today in local time: the UTC date would already be tomorrow in the evening.
            await assetService.instalarLicencia(assetId, Number(licenceSel), hoyLocal());
            enqueueSnackbar(t('software.installed_ok'), { variant: 'success' });
            setAdding(false);
            setSoftwareSel('');
            onChanged();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
        finally {
            setSubmitting(false);
        }
    };

    const uninstall = async (licenceId: number) => {
        setUninstalling(null);
        try {
            await assetService.desinstalarLicencia(assetId, licenceId, reason ? t(`software.uninstall_reasons.${reason}`) : undefined);
            enqueueSnackbar(t('software.uninstalled_ok'), { variant: 'success' });
            onChanged();
        }
        catch (err: unknown) {
            enqueueSnackbar(getApiErrorMessage(err, t('common.error_generic')), { variant: 'error' });
        }
    };

    return (<Stack spacing={2}>
        <SectionCard noPadding title={t('software.installed_on_asset')} icon={<AppsIcon fontSize="small"/>}
          actions={canOperate ? <Button size="small" startIcon={<AddIcon />} variant="outlined" onClick={() => setAdding(true)} disabled={adding}>{t('software.install_license')}</Button> : undefined}>
          {loading ? (<Box display="flex" justifyContent="center" py={3}><CircularProgress /></Box>)
            : installs.length === 0 ? (<Box sx={{ p: 2.5 }}><EmptyState compact title={t('software.no_installs')}/></Box>)
            : (<TableContainer>
              <Table size="small">
                <TableHead>
                  <TableRow>
                    <TableCell>{t('software.col_software')}</TableCell>
                    <TableCell>{t('software.col_version')}</TableCell>
                    <TableCell>{t('software.col_type')}</TableCell>
                    <TableCell>{t('software.col_install_date')}</TableCell>
                    {canOperate && <TableCell align="right">{t('common.actions')}</TableCell>}
                  </TableRow>
                </TableHead>
                <TableBody>
                  {installs.map((i) => (<TableRow key={i.INS_Instalacion} hover>
                      <TableCell>
                        <Typography fontWeight={500}>{i.licencia?.software?.SOF_Nombre ?? '-'}</Typography>
                        <Typography variant="caption" color="text.secondary">{i.licencia?.software?.SOF_Fabricante}</Typography>
                      </TableCell>
                      <TableCell>{i.licencia?.software?.SOF_Version ?? '-'}</TableCell>
                      <TableCell>{i.licencia?.tipo_licencia?.TLI_Nombre && <Chip size="small" label={i.licencia.tipo_licencia.TLI_Nombre}/>}</TableCell>
                      <TableCell>{formatDate(i.INS_Fecha_Instalacion, i18n.language)}</TableCell>
                      {canOperate && <TableCell align="right">
                        <Tooltip title={t('software.uninstall') as string}>
                          <IconButton aria-label={t('software.uninstall') as string} size="small" color="error" onClick={() => { setReason(''); setUninstalling(i.LIC_Licencia); }}>
                            <DeleteIcon fontSize="small"/>
                          </IconButton>
                        </Tooltip>
                      </TableCell>}
                    </TableRow>))}
                </TableBody>
              </Table>
            </TableContainer>)}
        </SectionCard>

        {adding && (<SectionCard title={t('software.install_license_title')}>
            <Stack direction="row" spacing={2} alignItems="center" useFlexGap flexWrap="wrap">
              <TextField select size="small" label={t('software.col_software')} value={softwareSel}
                onChange={(e) => setSoftwareSel(e.target.value === '' ? '' : Number(e.target.value))} sx={{ minWidth: 260, flex: '1 1 260px' }}>
                {software.map((s) => (<MenuItem key={s.SOF_Software} value={s.SOF_Software}>{s.SOF_Nombre} {s.SOF_Version ? `/ v${s.SOF_Version}` : ''}</MenuItem>))}
              </TextField>
              <TextField select size="small" label={t('software.col_license')} value={licenceSel}
                onChange={(e) => setLicenceSel(e.target.value === '' ? '' : Number(e.target.value))}
                disabled={!softwareSel || licences.length === 0}
                helperText={softwareSel && licences.length === 0 ? t('software.no_available_licenses') : ''} sx={{ minWidth: 260, flex: '1 1 260px' }}>
                {licences.map((l) => (<MenuItem key={l.LIC_Licencia} value={l.LIC_Licencia}
                    disabled={formCode(l.FCO_Forma_Conteo) !== 'SITIO' && l.LIC_Cantidad_Usada >= l.LIC_Cantidad_Total}>
                    #{l.LIC_Licencia} / {l.LIC_Cantidad_Usada}/{l.LIC_Cantidad_Total}
                    {l.LIC_Fecha_Vencimiento ? ` / ${t('software.expires_on', { date: formatDate(l.LIC_Fecha_Vencimiento, i18n.language) })}` : ''}
                  </MenuItem>))}
              </TextField>
              <Button onClick={() => setAdding(false)} disabled={submitting}>{t('common.cancel')}</Button>
              <Button variant="contained" onClick={() => void install()} disabled={!licenceSel || submitting} sx={{ minWidth: 130 }}>
                {submitting ? <CircularProgress size={20}/> : t('common.save')}
              </Button>
            </Stack>
          </SectionCard>)}

        <Dialog open={uninstalling != null} onClose={() => setUninstalling(null)} maxWidth="xs" fullWidth>
          <DialogTitle>{t('software.uninstall')}</DialogTitle>
          <DialogContent>
            <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>{t('software.confirm_uninstall')}</Typography>
            <TextField select fullWidth label={t('software.uninstall_reason')} value={reason} onChange={(e) => setReason(e.target.value)}>
              {UNINSTALL_REASONS.map((m) => (<MenuItem key={m} value={m}>{t(`software.uninstall_reasons.${m}`)}</MenuItem>))}
            </TextField>
          </DialogContent>
          <DialogActions>
            <Button color="inherit" onClick={() => setUninstalling(null)}>{t('common.cancel')}</Button>
            <Button variant="contained" color="error" disabled={!reason} onClick={() => uninstalling != null && void uninstall(uninstalling)}>{t('software.uninstall')}</Button>
          </DialogActions>
        </Dialog>
      </Stack>);
};

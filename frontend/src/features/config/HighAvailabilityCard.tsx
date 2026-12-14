import { useCallback, useEffect, useState } from 'react';
import {
    Alert, Box, Button, Chip, DialogActions, DialogContent, DialogTitle, LinearProgress, Skeleton, Stack, Table, TableBody,
    TableCell, TableHead, TableRow, TextField, ToggleButton, ToggleButtonGroup, Tooltip, Typography,
} from '@mui/material';
import DnsIcon from '@mui/icons-material/Dns';
import { useTranslation } from 'react-i18next';
import { useSnackbar } from 'notistack';
import { getApiErrorMessage } from '../../api/errors';
import { SectionCard } from '../../components/ui';
import { Dialog } from '../../components/ui/Dialog';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { configService, type HighAvailabilityService, type HighAvailabilityState } from './configService';

/** El agente escribe su estado cada 5 s (no es un cambio de datos, no llega por Mercure): se consulta. */
// The agent (deploy/ha/agente.sh) reports a refusal for lack of memory as HA_INSUFFICIENT_MEMORY:<max>.
const haFailure = (message: string, t: (key: string, options?: Record<string, unknown>) => string): string => {
    const memory = /^HA_INSUFFICIENT_MEMORY:(\d)$/.exec(message);
    return memory ? t('config.ha.insufficient_memory', { max: Number(memory[1]) }) : t('config.ha.failed', { message });
};

const POLL_PENDING_MS = 5000;
const POLL_IDLE_MS = 15000;

const serviceStatus = (s: HighAvailabilityService): 'success' | 'warning' | 'error' =>
    s.healthy >= s.expected ? 'success' : s.healthy > 0 ? 'warning' : 'error';

/**
 * Alta disponibilidad en este servidor: el administrador del sistema elige cuántas copias de la API y del frontend
 * corren (con dos o más, si una cae el sistema sigue respondiendo) y ve el estado de cada contenedor. Lo aplica el
 * agente ha_agente; si no responde, se explica cómo recuperarlo en vez de ofrecer un cambio que no ocurriría.
 */
export const HighAvailabilityCard = () => {
    const { t } = useTranslation();
    const { enqueueSnackbar } = useSnackbar();
    const [state, setState] = useState<HighAvailabilityState | null>(null);
    const [choice, setChoice] = useState<number | null>(null);
    const [password, setPassword] = useState('');
    const [confirming, setConfirming] = useState(false);
    const [saving, setSaving] = useState(false);

    const latest = useLatestRequest();
    const load = useCallback(async () => {
        const isLatest = latest();
        try {
            const state = await configService.getHighAvailability();
            // Una respuesta que llega tarde (recarga en vivo, filtro cambiado) no pisa la más reciente.
            if (isLatest())
                setState(state);
        }
        catch {
            if (isLatest())
                enqueueSnackbar(t('common.error_loading'), { variant: 'error' });
        }
    }, [enqueueSnackbar, latest, t]);

    useEffect(() => { void load(); }, [load]);
    useLiveRefresh(load, { resources: ['gov/ha'] });
    const pending = state?.pending ?? false;
    useEffect(() => {
        const id = window.setInterval(() => { void load(); }, pending ? POLL_PENDING_MS : POLL_IDLE_MS);
        return () => window.clearInterval(id);
    }, [load, pending]);

    const selected = choice ?? state?.copies ?? 1;
    const closeDialog = () => { setConfirming(false); setPassword(''); };

    const apply = async () => {
        setSaving(true);
        try {
            const vigente = latest();
            const solicitado = await configService.setHighAvailability(selected, password);
            if (vigente())
                setState(solicitado);
            setChoice(null);
            closeDialog();
            enqueueSnackbar(t('config.ha.requested'), { variant: 'success' });
        }
        catch (error: unknown) {
            enqueueSnackbar(getApiErrorMessage(error, t('common.error_save')), { variant: 'error' });
        }
        finally {
            setSaving(false);
        }
    };

    if (state === null) {
        return <SectionCard icon={<DnsIcon />} title={t('config.ha.title')} subtitle={t('config.ha.help')}><Skeleton height={120} /></SectionCard>;
    }

    const options = Array.from({ length: state.limits.max - state.limits.min + 1 }, (_, i) => state.limits.min + i);
    const memoryGb = state.host.memory_bytes ? (state.host.memory_bytes / 1_073_741_824).toFixed(1) : null;

    return (<SectionCard icon={<DnsIcon />} title={t('config.ha.title')} subtitle={t('config.ha.help')}>
        {!state.agent.alive
            ? <Alert severity="warning">{t('config.ha.agent_down')}</Alert>
            : (<Stack spacing={2}>
                {state.host.client_ip_visible === false
                    && <Alert severity="warning">{t('config.ha.client_ip_hidden', { engine: state.host.engine ?? '' })}</Alert>}
                <Box>
                    <Typography variant="subtitle2" gutterBottom>{t('config.ha.copies_label')}</Typography>
                    <ToggleButtonGroup exclusive color="primary" value={selected} disabled={pending || saving}
                        onChange={(_, value: number | null) => { if (value !== null) setChoice(value); }}>
                        {options.map((n) => {
                            const fits = n <= state.host.max_copies;
                            const button = (<ToggleButton key={n} value={n} disabled={!fits} sx={{ px: 2.5, textTransform: 'none' }}>
                                {t(n === 1 ? 'config.ha.option_one' : 'config.ha.option_many', { count: n })}
                            </ToggleButton>);
                            return fits ? button : <Tooltip key={n} title={t('config.ha.not_enough_memory')}><span>{button}</span></Tooltip>;
                        })}
                    </ToggleButtonGroup>
                    <Typography variant="body2" color="text.secondary" sx={{ mt: 1 }}>
                        {t(selected === 1 ? 'config.ha.explain_one' : 'config.ha.explain_many', { count: selected })}
                    </Typography>
                    {memoryGb && (<Typography variant="caption" color="text.secondary">
                        {t('config.ha.host', { cpus: state.host.cpus ?? '?', memory: memoryGb, max: state.host.max_copies })}
                    </Typography>)}
                </Box>

                {pending && (<Box>
                    <Typography variant="body2" gutterBottom>{t('config.ha.applying', { count: state.copies })}</Typography>
                    <LinearProgress />
                </Box>)}
                {state.applied && !state.applied.ok && state.applied.current
                    && <Alert severity="error">{haFailure(state.applied.message ?? '', t)}</Alert>}

                <Box>
                    <Button variant="contained" disabled={pending || saving || selected === state.copies} onClick={() => setConfirming(true)}>
                        {t('config.ha.apply')}
                    </Button>
                </Box>
            </Stack>)}

        <Table size="small" sx={{ mt: 2 }} aria-label={t('config.ha.services_title')}>
            <TableHead>
                <TableRow>
                    <TableCell>{t('config.ha.col_service')}</TableCell>
                    <TableCell>{t('config.ha.col_copies')}</TableCell>
                    <TableCell>{t('config.ha.col_state')}</TableCell>
                </TableRow>
            </TableHead>
            <TableBody>
                {state.services.map((s) => (<TableRow key={s.service}>
                    <TableCell>
                        <Typography variant="body2">{t(`config.ha.service.${s.service}`)}</Typography>
                        <Typography variant="caption" color="text.secondary">{s.containers.map((c) => c.name).join(', ')}</Typography>
                    </TableCell>
                    <TableCell>{t('config.ha.healthy_of', { healthy: s.healthy, expected: s.expected })}</TableCell>
                    <TableCell>
                        <Chip size="small" color={serviceStatus(s)} label={t(`config.ha.status_${serviceStatus(s)}`)} />
                    </TableCell>
                </TableRow>))}
            </TableBody>
        </Table>
        <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1 }}>{t('config.ha.single_note')}</Typography>

        <Dialog open={confirming} onClose={closeDialog} maxWidth="xs" fullWidth>
            <DialogTitle>{t('config.ha.confirm_title', { count: selected })}</DialogTitle>
            <DialogContent>
                <Typography variant="body2" sx={{ mb: 2 }}>{t('config.ha.confirm_text')}</Typography>
                <TextField autoFocus fullWidth type="password" autoComplete="current-password" label={t('config.ha.password')}
                    value={password} onChange={(e) => setPassword(e.target.value)}
                    onKeyDown={(e) => { if (e.key === 'Enter' && password) void apply(); }} />
            </DialogContent>
            <DialogActions>
                <Button onClick={closeDialog} disabled={saving}>{t('common.cancel')}</Button>
                <Button variant="contained" onClick={() => { void apply(); }} disabled={saving || !password}>{t('config.ha.apply')}</Button>
            </DialogActions>
        </Dialog>
    </SectionCard>);
};

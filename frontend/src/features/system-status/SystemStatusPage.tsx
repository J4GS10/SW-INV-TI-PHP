import { useCallback, useEffect, useState } from 'react';
import { Alert, Box, Skeleton, Stack, Typography } from '@mui/material';
import { useTranslation } from 'react-i18next';
import { PageHeader } from '../../components/ui';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { formatRelativeDate } from '../../utils/dates';
import { HighAvailabilityCard } from './HighAvailabilityCard';
import { StatusCards } from './StatusCards';
import { systemStatusService, type SystemStatus } from './systemStatusService';
import { useHighAvailability } from './useHighAvailability';

const REFRESH_MS = 60_000;

/** Everything the system administrator needs to know about the installation, without leaving the system. */
export const SystemStatusPage = () => {
  const { t, i18n } = useTranslation();
  const [status, setStatus] = useState<SystemStatus | null>(null);
  const [failed, setFailed] = useState(false);
  const availability = useHighAvailability();
  const latest = useLatestRequest();
  const load = useCallback(async () => {
    const isLatest = latest();
    try {
      const fresh = await systemStatusService.get();
      if (!isLatest()) return;
      setStatus(fresh);
      setFailed(false);
    } catch {
      if (isLatest()) setFailed(true);
    }
  }, [latest]);
  useEffect(() => {
    void Promise.resolve().then(load);
    const timer = window.setInterval(() => { void load(); }, REFRESH_MS);
    return () => window.clearInterval(timer);
  }, [load]);

  return (
    <Box>
      <PageHeader title={t('menu.system_status')} subtitle={t('system_status.subtitle')} badge={status ? t('system_status.version', { version: status.version }) : undefined}/>
      <Stack spacing={3}>
        {failed || availability.failed ? <Alert severity="error">{t('system_status.error')}</Alert> : null}
        {status ? (
          <Box>
            <StatusCards status={status} services={availability.state}/>
            <Typography variant="caption" color="text.secondary" component="p" sx={{ mt: 1 }}>
              {status.reading
                ? t('system_status.measured', { when: formatRelativeDate(new Date(status.reading.at * 1000), i18n.language) })
                : t('system_status.not_measured')}
            </Typography>
          </Box>
        ) : !failed && <Skeleton variant="rounded" height={180}/>}
        <HighAvailabilityCard availability={availability}/>
      </Stack>
    </Box>
  );
};

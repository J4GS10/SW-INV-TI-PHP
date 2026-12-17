import { useEffect, useState } from 'react';
import { Alert, Button, Stack } from '@mui/material';
import { Link as RouterLink, useLocation } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import client from '../api/axios';
import { useAuth } from '../context/auth-context';

interface SystemAlert {
  code: string;
  message: string;
}

const STATUS_PATH = '/config/estado';
/** Solved by giving somebody else an account, not in the system status. */
const SOLVED_WITH_ACCOUNTS = ['IT_ADMIN_SINGLE', 'SITE_APPROVER_SINGLE'];
const USERS_PATH = '/usuarios';
const REFRESH_MS = 5 * 60 * 1000;
const WHO_KEEPS_THE_SYSTEM_RUNNING = ['SUPER_ADMIN', 'ADMIN_TI'];

/** Open system problems (backups, disk, mail), visible only to whoever can fix them. */
export const SystemAlertsBanner = () => {
  const { t } = useTranslation();
  const { user } = useAuth();
  const { pathname } = useLocation();
  const [alerts, setAlerts] = useState<SystemAlert[]>([]);
  const visible = !!user && WHO_KEEPS_THE_SYSTEM_RUNNING.includes(user.role);

  useEffect(() => {
    if (!visible) return undefined;
    const load = () => { client.get<SystemAlert[]>('/gov/alerts').then((r) => setAlerts(r.data)).catch(() => undefined); };
    load();
    const timer = window.setInterval(load, REFRESH_MS);
    return () => window.clearInterval(timer);
  }, [visible]);

  if (!visible || alerts.length === 0) return null;
  // Los avisos llevan al estado del sistema a quien puede verlo.
  const canOpenStatus = user?.role === 'SUPER_ADMIN' && pathname !== STATUS_PATH;
  return (<Stack spacing={1} sx={{ mb: 2 }} role="status">
      {alerts.map((a) => <Alert key={a.code} severity="warning"
        action={canOpenStatus && SOLVED_WITH_ACCOUNTS.includes(a.code) ? <Button color="inherit" size="small" component={RouterLink} to={USERS_PATH}>{t('system_status.open_users')}</Button> : canOpenStatus ? <Button color="inherit" size="small" component={RouterLink} to={STATUS_PATH}>{t('system_status.open')}</Button> : undefined}>{t(`system_alerts.${a.code}`, { defaultValue: a.message })}</Alert>)}
    </Stack>);
};

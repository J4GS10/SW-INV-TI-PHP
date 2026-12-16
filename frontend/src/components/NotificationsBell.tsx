import { useEffect, useState } from 'react';
import {
  Badge, Box, Button, Divider, IconButton, List, ListItemButton, ListItemText, Popover, Stack, Tooltip, Typography,
} from '@mui/material';
import NotificationsIcon from '@mui/icons-material/NotificationsNone';
import SettingsOutlinedIcon from '@mui/icons-material/SettingsOutlined';
import { useNavigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';

import { inventarioService } from '../api/inventarioService';
import { useAuth } from '../context/auth-context';
import { rutaDeLista, pendientesDeRol, porAtender } from '../features/dashboard/atencion';
import { alertService, type Inbox } from '../features/alerts/alertService';
import { alertLink, alertTitle } from '../features/alerts/alertText';
import { AlertPreferencesDialog } from '../features/alerts/AlertPreferencesDialog';
import { useLiveTick } from '../hooks/useLiveRefresh';
import { LIVE } from '../hooks/liveResources';
import { usePermissions } from '../hooks/usePermissions';
import type { ItemAtencion } from '../types/kardex';
import { formatRelativeDate, parseApiDate } from '../utils/dates';
import { APP_ROLES } from '../utils/roles';

/**
 * Campana del sistema, con dos secciones:
 * - «Avisos»: los de umbral que la persona pidió (stock, tinta, licencias, garantías…), llegan una vez
 *   al cruzar el umbral y se marcan como leídos. Su tema propio de Mercure (`me/notificaciones`) la recarga.
 * - «Pendientes de mi rol»: la bandeja de atención (préstamos vencidos, ingresos por confirmar…).
 * La insignia suma avisos sin leer y pendientes urgentes. Todo se actualiza en vivo.
 */
export const NotificationsBell = ({ showPending = true }: { showPending?: boolean }) => {
  const { t, i18n } = useTranslation();
  const navigate = useNavigate();
  const { user } = useAuth();
  const { canReceiveAlerts } = usePermissions();
  const [items, setItems] = useState<ItemAtencion[]>([]);
  const [inbox, setInbox] = useState<Inbox>({ unread: 0, items: [] });
  const [anchor, setAnchor] = useState<HTMLElement | null>(null);
  const [prefsOpen, setPrefsOpen] = useState(false);

  // Los pendientes cambian con lo que se mueve en equipos, personas, consumibles, software y compras;
  // los avisos propios llegan por el tema de la persona.
  const tickPendientes = useLiveTick({ resources: [...LIVE.equipos, ...LIVE.consumibles, ...LIVE.software, ...LIVE.compras, ...LIVE.personas] });
  const tickAvisos = useLiveTick({ resources: ['me/notificaciones'] });
  useEffect(() => {
    if (!showPending) return undefined;
    let vivo = true;
    inventarioService.atencion()
      .then((r) => { if (vivo) setItems(pendientesDeRol(r, user?.role)); })
      .catch(() => undefined);
    return () => { vivo = false; };
  }, [showPending, user?.role, tickPendientes]);
  useEffect(() => {
    if (!canReceiveAlerts) return undefined;
    let vivo = true;
    alertService.inbox()
      .then((r) => { if (vivo) setInbox(r); })
      .catch(() => undefined);
    return () => { vivo = false; };
  }, [canReceiveAlerts, tickAvisos]);

  // Same rule as the «Mis pendientes» card: urgent and normal items count; informative ones do not.
  const urgentes = porAtender(items);
  const total = urgentes + inbox.unread;
  const etiqueta = inbox.unread > 0
    ? `${t('alerts.bell.label_unread', { count: inbox.unread })} · ${t('notifications.title', { count: urgentes })}`
    : t('notifications.title', { count: urgentes });

  const openToLeft = !!anchor && anchor.getBoundingClientRect().left > window.innerWidth / 2;

  const abrirAviso = async (id: number, link: string | null, leido: boolean) => {
    setAnchor(null);
    if (!leido) {
      try { setInbox(await alertService.markRead(id)); } catch { /* se reintenta al abrir otra vez */ }
    }
    if (link) navigate(link);
  };

  return (
    <>
      <Tooltip title={etiqueta}>
        {/* El nombre accesible empieza con el número que muestra la insignia (el total, o «99+» pasado el
            máximo): quien usa lector de pantalla o voz la encuentra por lo que ve (WCAG 2.5.3). */}
        <IconButton size="small" aria-label={total > 0 ? `${total > 99 ? '99+' : total} · ${etiqueta}` : etiqueta} aria-haspopup="dialog" onClick={(e) => setAnchor(e.currentTarget)}>
          <Badge badgeContent={total} color={inbox.unread > 0 ? 'error' : 'warning'} max={99}>
            <NotificationsIcon fontSize="small" />
          </Badge>
        </IconButton>
      </Tooltip>
      <Popover
        open={!!anchor}
        anchorEl={anchor}
        onClose={() => setAnchor(null)}
        // In the side menu it opens to the right; in the top bar (right edge) it opens to the left.
        anchorOrigin={{ vertical: 'bottom', horizontal: openToLeft ? 'right' : 'left' }}
        transformOrigin={{ vertical: 'top', horizontal: openToLeft ? 'right' : 'left' }}
        slotProps={{ paper: { sx: { width: { xs: 'calc(100vw - 32px)', sm: 380 }, maxHeight: '75vh', display: 'flex', flexDirection: 'column' } } }}
      >
        <Box sx={{ overflowY: 'auto' }}>
          {canReceiveAlerts && (
            <>
              <Stack direction="row" alignItems="center" sx={{ px: 2, py: 1, gap: 1 }}>
                <Typography variant="subtitle2" sx={{ flex: 1 }}>
                  {t('alerts.bell.label')}{inbox.unread > 0 && <Box component="span" sx={{ color: 'text.secondary', fontWeight: 400 }}> · {t('alerts.bell.unread', { count: inbox.unread })}</Box>}
                </Typography>
                {inbox.unread > 0 && (
                  <Button size="small" onClick={async () => { try { setInbox(await alertService.markAllRead()); } catch { /* sin cambio */ } }}>
                    {t('alerts.bell.mark_all')}
                  </Button>
                )}
                <Tooltip title={t('alerts.bell.settings')}>
                  <IconButton size="small" aria-label={t('alerts.bell.settings')} onClick={() => { setAnchor(null); setPrefsOpen(true); }}>
                    <SettingsOutlinedIcon fontSize="small" />
                  </IconButton>
                </Tooltip>
              </Stack>
              {inbox.items.length === 0 ? (
                <Typography variant="body2" color="text.secondary" sx={{ px: 2, pb: 1.5 }}>{t('alerts.bell.empty')}</Typography>
              ) : (
                <List dense disablePadding>
                  {inbox.items.map((n) => {
                    const fecha = parseApiDate(n.created_at);
                    return (
                      <ListItemButton key={n.id} onClick={() => void abrirAviso(n.id, alertLink(n.kind, user?.role), n.read)}
                        sx={{ alignItems: 'flex-start', bgcolor: n.read ? undefined : 'action.selected' }}>
                        <ListItemText
                          primary={alertTitle(n, t, i18n.language)}
                          primaryTypographyProps={{ fontWeight: n.read ? 400 : 700, sx: { whiteSpace: 'normal', textDecoration: n.open ? 'none' : 'line-through' } }}
                          secondary={[n.kind !== 'digest' && n.kind !== 'data_quality' ? t(`alerts.kinds.${n.kind}`) : null, fecha ? formatRelativeDate(fecha, i18n.language) : null,
                            n.open ? null : t('alerts.bell.resolved')].filter(Boolean).join(' · ')}
                        />
                      </ListItemButton>
                    );
                  })}
                </List>
              )}
            </>
          )}
          {showPending && (
            <>
              {canReceiveAlerts && <Divider />}
              <Box sx={{ px: 2, py: 1 }}>
                <Typography variant="subtitle2">
                  {t('attention.my_title')}{urgentes > 0 && <Box component="span" sx={{ color: 'text.secondary', fontWeight: 400 }}> · {t('notifications.title', { count: urgentes })}</Box>}
                </Typography>
              </Box>
              {items.length === 0 ? (
                <Typography variant="body2" color="text.secondary" sx={{ px: 2, pb: 1.5 }}>{t('attention.all_clear')}</Typography>
              ) : (
                <List dense disablePadding>
                  {items.map((i) => (
                    <ListItemButton key={i.clave} onClick={() => { setAnchor(null); navigate(rutaDeLista(i.clave, user?.role)); }}>
                      <ListItemText primary={t(`attention.items.${i.clave}.title`, { count: i.total })}
                        secondary={i.severidad === 'alta' ? t('attention.severity.alta') : undefined} primaryTypographyProps={{ sx: { whiteSpace: 'normal' } }} />
                    </ListItemButton>
                  ))}
                </List>
              )}
            </>
          )}
        </Box>
      </Popover>
      {prefsOpen && <AlertPreferencesDialog open onClose={() => setPrefsOpen(false)} />}
    </>
  );
};

/**
 * The bell for the signed-in person: pending work only for inventory roles (Consulta attends none and the
 * security administrator does not see the inventory); hidden when the role gets neither pending work nor alerts.
 * The same component sits in the side menu (desktop) and in the top bar (phone and tablet).
 */
export const RoleNotificationsBell = () => {
  const { user } = useAuth();
  const { canReceiveAlerts } = usePermissions();
  const inventory = !!user?.role && APP_ROLES.includes(user.role) && user.role !== 'CONSULTA';
  if (!inventory && !canReceiveAlerts) return null;
  return <NotificationsBell showPending={inventory} />;
};

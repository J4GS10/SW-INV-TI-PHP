import { useState } from 'react';
import { Box, Button, Card, CardActionArea, CardContent, Chip, Grid, Typography } from '@mui/material';
import type { SvgIconComponent } from '@mui/icons-material';
import AddBoxIcon from '@mui/icons-material/AddBox';
import ApprovalIcon from '@mui/icons-material/Approval';
import AssignmentIndIcon from '@mui/icons-material/AssignmentInd';
import BadgeIcon from '@mui/icons-material/Badge';
import BuildIcon from '@mui/icons-material/Build';
import CalendarMonthIcon from '@mui/icons-material/CalendarMonth';
import ComputerIcon from '@mui/icons-material/Computer';
import FactCheckIcon from '@mui/icons-material/FactCheck';
import Inventory2Icon from '@mui/icons-material/Inventory2';
import PolicyIcon from '@mui/icons-material/Policy';
import EditNoteIcon from '@mui/icons-material/EditNote';
import ReceiptLongIcon from '@mui/icons-material/ReceiptLong';
import SwapHorizIcon from '@mui/icons-material/SwapHoriz';
import TimelineIcon from '@mui/icons-material/Timeline';
import { Link as RouterLink, Navigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { PageHeader } from '../../components/ui';
import { useAuth } from '../../context/auth-context';
import { useWorkspace } from '../../context/workspace-context';
import { usePermissions } from '../../hooks/usePermissions';
import type { ExtraFunction, UserRole } from '../../types/auth';
import type { ItemAtencion } from '../../types/kardex';
import { AttentionInbox } from './AttentionInbox';
import { SetupGuide } from './SetupGuide';

interface Task {
  key: string;
  to: string;
  icon: SvgIconComponent;
  /** Pending item the server counts for this task. */
  pending?: string;
  /**
   * Menu entry the card opens: its title is the menu's, so a screen has one name everywhere.
   * Without it (an action or a filtered list) the card has its own title.
   */
  menu?: string;
}

const NEW_RECEIPT: Task = { key: 'new_receipt', to: '/ingresos/nuevo', icon: AddBoxIcon };
const RECEIPTS: Task = { key: 'receipts', menu: 'goods_receipts', to: '/ingresos', icon: ReceiptLongIcon };
const CONFIRM: Task = { key: 'confirm', to: '/ingresos?estado=REGISTERED', icon: FactCheckIcon, pending: 'INGRESO_POR_CONFIRMAR' };
const COMPLETE: Task = { key: 'complete', menu: 'pending_units', to: '/ingresos/por-completar', icon: EditNoteIcon, pending: 'ACTIVO_POR_COMPLETAR' };
const ASSIGN: Task = { key: 'assign', menu: 'movements', to: '/operaciones/movimientos', icon: AssignmentIndIcon };
const REPAIR: Task = { key: 'repair', menu: 'maintenance', to: '/mantenimiento', icon: BuildIcon };
const FIND: Task = { key: 'find', menu: 'assets', to: '/activos', icon: ComputerIcon };
const STOCK: Task = { key: 'stock', menu: 'stock_report', to: '/compras/stock', icon: Inventory2Icon };
const MONTH_END: Task = { key: 'month_end', menu: 'month_end', to: '/contabilidad/cierre', icon: CalendarMonthIcon };
const APPROVE: Task = { key: 'approve', menu: 'approvals', to: '/aprobaciones', icon: ApprovalIcon, pending: 'APROBACION_PENDIENTE' };
const PEOPLE: Task = { key: 'people', menu: 'persons', to: '/empleados', icon: BadgeIcon };
const AUDIT: Task = { key: 'audit', menu: 'audit', to: '/auditoria', icon: PolicyIcon };
const TRACE: Task = { key: 'trace', menu: 'traceability', to: '/trazabilidad', icon: TimelineIcon };

const TASKS_BY_ROLE: Partial<Record<UserRole, Task[]>> = {
  COMPRAS: [NEW_RECEIPT, RECEIPTS, STOCK, MONTH_END],
  TECNICO: [CONFIRM, COMPLETE, ASSIGN, REPAIR, FIND],
  ADMIN_TI: [APPROVE, CONFIRM, ASSIGN, FIND, PEOPLE, STOCK],
  AUDITOR: [AUDIT, TRACE, STOCK, FIND],
  CONSULTA: [FIND, RECEIPTS],
};

/** Cards that an additional function adds to those of the role. */
const TASKS_BY_FUNCTION: Partial<Record<ExtraFunction, Task>> = { APPROVE_REQUESTS: APPROVE, VIEW_INVENTORY: FIND, REGISTER_EMPLOYEES: PEOPLE };

/** Roles that receive no pending work from the server. */
const WITHOUT_PENDING: UserRole[] = ['CONSULTA'];

/** First screen after signing in: what is pending today and the usual tasks of the role, one click away. */
export const TaskHomePage = () => {
  const { t } = useTranslation();
  const { user } = useAuth();
  const role = user?.role;
  const { abrirEntrega } = useWorkspace();
  const { canOperate, canAdminInventory, canRegisterAssets } = usePermissions();
  const tasks = [...((role && TASKS_BY_ROLE[role]) || []), ...(user?.functions ?? []).flatMap((f) => TASKS_BY_FUNCTION[f] ?? [])];
  const [pending, setPending] = useState<ItemAtencion[]>([]);
  // Administran el sistema: su trabajo está en Usuarios y accesos.
  if (role === 'SUPER_ADMIN' || role === 'ADMIN_SEGURIDAD') return <Navigate to="/usuarios" replace/>;

  return (<Box>
      {/* Lo que se registra a diario: el formulario se abre de una vez, sin pasar por su lista. */}
      <PageHeader title={t('tasks.title')} subtitle={t('tasks.subtitle')} actions={canOperate ? <>
        <Button variant="contained" startIcon={<AssignmentIndIcon/>} onClick={() => abrirEntrega()}>{t('palette.actions.handover')}</Button>
        <Button variant="outlined" startIcon={<SwapHorizIcon/>} component={RouterLink} to="/operaciones/movimientos?crear=1">{t('palette.actions.movements')}</Button>
        <Button variant="outlined" startIcon={<BuildIcon/>} component={RouterLink} to="/mantenimiento?crear=1">{t('palette.actions.maintenance')}</Button>
        {canRegisterAssets && <Button variant="outlined" startIcon={<AddBoxIcon/>} component={RouterLink} to="/activos?nuevo=1">{t('palette.actions.new_asset')}</Button>}
      </> : undefined}/>
      {canAdminInventory && <SetupGuide/>}
      {role && !WITHOUT_PENDING.includes(role) && <AttentionInbox onLoaded={setPending}/>}
      <Grid container spacing={2}>
        {tasks.map((task) => (<Grid key={task.key} size={{ xs: 12, sm: 6, md: 4 }}>
            <Card variant="outlined" sx={{ height: '100%' }}>
              <CardActionArea component={RouterLink} to={task.to} sx={{ height: '100%' }}>
                <CardContent sx={{ display: 'flex', gap: 1.5, alignItems: 'flex-start' }}>
                  <task.icon color="primary"/>
                  <Box sx={{ flex: 1, minWidth: 0 }}>
                    <Typography variant="subtitle1" component="span" sx={{ fontWeight: 700, display: 'block' }}>{task.menu ? t(`menu.${task.menu}`) : t(`tasks.items.${task.key}.title`)}</Typography>
                    <Typography variant="body2" color="text.secondary">{t(`tasks.items.${task.key}.help`)}</Typography>
                  </Box>
                  {pending.find((p) => p.clave === task.pending && p.total > 0) && <Chip size="small" color="warning" label={pending.find((p) => p.clave === task.pending)?.total}/>}
                </CardContent>
              </CardActionArea>
            </Card>
          </Grid>))}
      </Grid>
    </Box>);
};

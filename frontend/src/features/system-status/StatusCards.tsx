import { Grid } from '@mui/material';
import BackupIcon from '@mui/icons-material/Backup';
import CloudDoneIcon from '@mui/icons-material/CloudDone';
import MailOutlineIcon from '@mui/icons-material/MailOutline';
import MemoryIcon from '@mui/icons-material/Memory';
import SdStorageIcon from '@mui/icons-material/SdStorage';
import SpeedIcon from '@mui/icons-material/Speed';
import StorageIcon from '@mui/icons-material/Storage';
import { useNavigate } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { formatBytes } from '../../components/file-preview/filePreview';
import { KpiCard } from '../../components/ui/KpiCard';
import type { IconComponent } from '../../types/ui';
import { formatRelativeDate } from '../../utils/dates';
import type { HighAvailabilityState } from '../config/configService';
import { levelOf, type Level } from './levels';
import type { SystemStatus } from './systemStatusService';

interface CardData { key: string; icon: IconComponent; value: string; detail?: string; level: Level; to?: string }

const percent = (part: number, whole: number) => Math.round((100 * part) / whole);

/** One card per thing that can run out or fail; the colour says whether something must be done. */
export const StatusCards = ({ status, services }: { status: SystemStatus; services: HighAvailabilityState | null }) => {
  const { t, i18n } = useTranslation();
  const navigate = useNavigate();
  const { reading, mail } = status;
  const ago = (seconds: number) => formatRelativeDate(new Date(seconds * 1000), i18n.language);
  const cards: CardData[] = [];

  if (reading?.backups_here) {
    const last = reading.last_backup_at;
    cards.push({
      key: 'backup', icon: BackupIcon, value: last === null ? t('system_status.none') : ago(last),
      detail: last === null ? undefined : t('system_status.backup_detail', { count: reading.backups, size: formatBytes(reading.last_backup_bytes ?? 0) }),
      level: last === null ? 'error' : levelOf((reading.at - last) / 3600, 2, 3),
    });
    const replica = services?.services.find((s) => s.service === 'backup_replica');
    const replicaState = !reading.replica_configured ? 'missing' : !replica ? 'unknown' : replica.healthy > 0 ? 'ok' : replica.containers.some((c) => c.starting) ? 'starting' : 'failing';
    cards.push({
      key: 'replica', icon: CloudDoneIcon, value: t(`system_status.replica_${replicaState}`), detail: t('system_status.replica_detail'),
      level: replicaState === 'ok' ? 'success' : replicaState === 'failing' ? 'error' : replicaState === 'missing' ? 'warning' : 'info',
    });
  }
  if (reading?.disk_total_bytes && reading.disk_free_bytes !== null) {
    const used = percent(reading.disk_total_bytes - reading.disk_free_bytes, reading.disk_total_bytes);
    cards.push({
      key: 'disk', icon: SdStorageIcon, value: t('system_status.free', { size: formatBytes(reading.disk_free_bytes) }),
      detail: t('system_status.used_of', { percent: used, total: formatBytes(reading.disk_total_bytes) }), level: levelOf(used, 80, 90),
    });
  }
  if (reading) {
    const used = percent(reading.database_bytes, reading.database_limit_bytes);
    cards.push({
      key: 'database', icon: StorageIcon, value: formatBytes(reading.database_bytes),
      detail: t('system_status.used_of', { percent: used, total: formatBytes(reading.database_limit_bytes) }), level: levelOf(used, 80, 90),
    });
  }
  const host = services?.agent.alive ? services.host : null;
  if (host?.memory_bytes && host.memory_used_bytes != null) {
    const used = percent(host.memory_used_bytes, host.memory_bytes);
    cards.push({
      key: 'memory', icon: MemoryIcon, value: formatBytes(host.memory_used_bytes),
      detail: t('system_status.used_of', { percent: used, total: formatBytes(host.memory_bytes) }), level: levelOf(used, 80, 90),
    });
  }
  if (host && host.cpu_used_percent != null) {
    cards.push({
      key: 'cpu', icon: SpeedIcon, value: `${Math.round(host.cpu_used_percent)} %`, detail: t('system_status.cpu_detail', { count: host.cpus ?? 0 }),
      level: levelOf(host.cpu_used_percent, 80, 95),
    });
  }
  cards.push({
    key: 'mail', icon: MailOutlineIcon, to: '/config/directorio',
    value: !mail.configured ? t('system_status.mail_off') : mail.failed > 0 ? t('system_status.mail_failed', { count: mail.failed }) : t('system_status.mail_ok'),
    detail: t('system_status.mail_pending', { count: mail.pending }), level: mail.failed > 0 ? 'error' : mail.configured ? 'success' : 'warning',
  });

  return (
    <Grid container spacing={2}>
      {cards.map((c) => (
        <Grid key={c.key} size={{ xs: 6, md: 4, lg: 3 }}>
          <KpiCard title={t(`system_status.${c.key}`)} value={c.value} icon={c.icon} tone={c.level} subtitle={c.detail}
            onClick={c.to ? () => navigate(c.to as string) : undefined}/>
        </Grid>
      ))}
    </Grid>
  );
};

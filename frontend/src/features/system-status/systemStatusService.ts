import client from '../../api/axios';

/** What the worker last measured (every five minutes). Null values cannot be known on this installation. */
export interface ResourceReading {
  at: number;
  backups_here: boolean;
  last_backup_at: number | null;
  last_backup_bytes: number | null;
  backups: number;
  replica_configured: boolean;
  disk_total_bytes: number | null;
  disk_free_bytes: number | null;
  database_bytes: number;
  database_limit_bytes: number;
}

export interface SystemStatus {
  version: string;
  reading: ResourceReading | null;
  mail: { configured: boolean; pending: number; failed: number };
}

export const systemStatusService = {
  get: async (): Promise<SystemStatus> => (await client.get<SystemStatus>('/gov/system-status')).data,
};

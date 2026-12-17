import client from '../../api/axios';

export type DestinationType = 'sftp' | 'smb' | 's3';
export type DestinationField = 'host' | 'port' | 'user' | 'secret' | 'path' | 'container' | 'domain' | 'endpoint' | 'region';

/** The secret is sent and never received. */
export type Destination = { type: DestinationType } & Partial<Record<Exclude<DestinationField, 'port'>, string>> & { port?: number };

export interface CopyState { state: 'ok' | 'copying' | 'failing'; last_ok: number | null; error: string | null }

export interface BackupDestinationState {
  /** Whether the service that makes the copy is running. */
  alive: boolean;
  state: 'missing' | 'starting' | 'ok' | 'failing' | 'unknown';
  folder: CopyState | null;
  remote: CopyState | null;
  network: { destination: Destination; fingerprints: string[]; copy: CopyState | null } | null;
  /** The destination being tried or, without one, why the last was refused. */
  request: { pending: boolean; destination: Destination | null; error: string | null } | null;
}

const URL = '/gov/backup-destination';

export const backupDestinationService = {
  get: async (): Promise<BackupDestinationState> => (await client.get<BackupDestinationState>(URL)).data,
  change: async (destination: Destination, password: string): Promise<BackupDestinationState> =>
    (await client.put<BackupDestinationState>(URL, { destination, password })).data,
  remove: async (password: string): Promise<BackupDestinationState> =>
    (await client.delete<BackupDestinationState>(URL, { data: { password } })).data,
};

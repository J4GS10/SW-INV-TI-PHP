import { render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, expect, test, vi } from 'vitest';

const { get, getHighAvailability } = vi.hoisted(() => ({ get: vi.fn(), getHighAvailability: vi.fn() }));
vi.mock('react-i18next', () => {
  const t = (key: string, p?: Record<string, unknown>) => (p ? `${key} ${Object.values(p).join(' ')}` : key);
  return { useTranslation: () => ({ t, i18n: { language: 'es' } }), initReactI18next: { type: '3rdParty', init: () => undefined } };
});
vi.mock('notistack', () => ({ useSnackbar: () => ({ enqueueSnackbar: vi.fn() }) }));
vi.mock('../../hooks/useLiveRefresh', () => ({ useLiveRefresh: () => undefined }));
vi.mock('../../components/ui', () => ({
  PageHeader: ({ title }: { title: string }) => <h1>{title}</h1>,
  SectionCard: ({ children }: { children: React.ReactNode }) => <section>{children}</section>,
}));
vi.mock('./systemStatusService', () => ({ systemStatusService: { get } }));
vi.mock('../config/configService', () => ({ configService: { getHighAvailability } }));

import { levelOf } from './levels';
import { SystemStatusPage } from './SystemStatusPage';

const GB = 1024 ** 3;
const service = (name: string, over = {}) => ({
  service: name, scaled: false, expected: 1, healthy: 1,
  containers: [{ name, state: 'running', detail: 'Up', healthy: true, starting: false, usage: { cpu_percent: 12.5, memory_bytes: 2 * GB, memory_limit_bytes: 3 * GB } }], ...over,
});
const availability = {
  agent: { alive: true, last_seen: 1 }, copies: 1, limits: { min: 1, max: 4 }, pending: false, applied: null,
  host: { cpus: 8, memory_bytes: 16 * GB, max_copies: 4, engine: 'Ubuntu', client_ip_visible: true, cpu_used_percent: 9.6, memory_used_bytes: 4 * GB },
  services: [service('oracle'), service('backup_replica')],
};
const now = Math.floor(Date.now() / 1000);
const reading = {
  at: now, backups_here: true, last_backup_at: now - 1200, last_backup_bytes: 2048, backups: 14, replica_configured: true,
  disk_total_bytes: 100 * GB, disk_free_bytes: 5 * GB, database_bytes: 3 * GB, database_limit_bytes: 12 * GB,
};
const show = () => render(<MemoryRouter><SystemStatusPage/></MemoryRouter>);

beforeEach(() => { vi.clearAllMocks(); getHighAvailability.mockResolvedValue(availability); });

test('shows backups, disk, database and what each service uses', async () => {
  get.mockResolvedValue({ version: '2.0.0', reading, mail: { configured: true, pending: 0, failed: 2 } });
  show();
  expect(await screen.findByText('system_status.used_of 25 12.0 GB')).toBeTruthy();
  expect(screen.getByText('system_status.free 5.0 GB')).toBeTruthy();
  expect(screen.getByText('system_status.mail_failed 2')).toBeTruthy();
  expect(await screen.findByText('system_status.replica_ok')).toBeTruthy();
  expect(screen.getAllByText('2.0 GB / 3.0 GB')).toHaveLength(2);
});

test('before the first measurement it says so instead of showing zeros', async () => {
  get.mockResolvedValue({ version: '2.0.0', reading: null, mail: { configured: false, pending: 0, failed: 0 } });
  show();
  expect(await screen.findByText('system_status.not_measured')).toBeTruthy();
  expect(screen.queryByText('system_status.database')).toBeNull();
});

test('without the agent the services are unknown, not down', async () => {
  get.mockResolvedValue({ version: '2.0.0', reading, mail: { configured: true, pending: 0, failed: 0 } });
  getHighAvailability.mockResolvedValue({ ...availability, agent: { alive: false, last_seen: null }, services: [service('oracle', { healthy: 0, containers: [] })] });
  show();
  expect(await screen.findByText('config.ha.status_unknown')).toBeTruthy();
  expect(screen.queryByText('config.ha.status_error')).toBeNull();
});

test('the colour changes when something must be watched and when it must be fixed', () => {
  expect([79, 80, 90].map((v) => levelOf(v, 80, 90))).toEqual(['success', 'warning', 'error']);
});

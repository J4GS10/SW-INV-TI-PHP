import { useCallback, useEffect, useState } from 'react';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { backupDestinationService, type BackupDestinationState, type Destination } from './backupDestinationService';

const POLL_PENDING_MS = 2000;
const POLL_IDLE_MS = 15000;
/** The service gives up on its own well before this. */
const MAX_WAIT_MS = 5 * 60_000;

/** What came of a test: `saved`, `timeout` (still going on) or the code of what failed. */
export type TestOutcome = string;

export interface BackupDestination {
  state: BackupDestinationState | null;
  failed: boolean;
  /** Asks for the destination to be tried and waits for the answer. */
  test: (destination: Destination, password: string) => Promise<TestOutcome>;
  remove: (password: string) => Promise<void>;
}

/** The service writes its state every few seconds (it is not a change of data, so no live notice arrives): it is polled. */
export function useBackupDestination(): BackupDestination {
  const [state, setState] = useState<BackupDestinationState | null>(null);
  const [failed, setFailed] = useState(false);
  const latest = useLatestRequest();
  const load = useCallback(async () => {
    const isLatest = latest();
    try {
      const fresh = await backupDestinationService.get();
      if (!isLatest()) return;
      setState(fresh);
      setFailed(false);
    } catch {
      if (isLatest()) setFailed(true);
    }
  }, [latest]);
  useEffect(() => { void Promise.resolve().then(load); }, [load]);
  useLiveRefresh(load, { resources: ['gov/backup-destination'] });
  const pending = state?.request?.pending ?? false;
  useEffect(() => {
    const id = window.setInterval(() => { void load(); }, pending ? POLL_PENDING_MS : POLL_IDLE_MS);
    return () => window.clearInterval(id);
  }, [load, pending]);

  const test = useCallback(async (destination: Destination, password: string): Promise<TestOutcome> => {
    let current = await backupDestinationService.change(destination, password);
    const limit = Date.now() + MAX_WAIT_MS;
    while (current.request?.pending && Date.now() < limit) {
      await new Promise((resolve) => { window.setTimeout(resolve, POLL_PENDING_MS); });
      // A lost answer is not the answer to the test: it is asked again.
      current = await backupDestinationService.get().catch(() => current);
    }
    latest(); // an older reading on its way must not undo this one
    setState(current);
    return current.request?.pending ? 'timeout' : current.request?.error ?? 'saved';
  }, [latest]);

  const remove = useCallback(async (password: string) => {
    const fresh = await backupDestinationService.remove(password);
    latest();
    setState(fresh);
  }, [latest]);

  return { state, failed, test, remove };
}

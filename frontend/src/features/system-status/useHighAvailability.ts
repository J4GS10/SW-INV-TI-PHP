import { useCallback, useEffect, useState } from 'react';
import { useLatestRequest } from '../../hooks/useLatestRequest';
import { useLiveRefresh } from '../../hooks/useLiveRefresh';
import { configService, type HighAvailabilityState } from '../config/configService';

const POLL_PENDING_MS = 5000;
const POLL_IDLE_MS = 15000;

export interface HighAvailability {
  state: HighAvailabilityState | null;
  failed: boolean;
  /** Asks for another number of copies; the answer replaces what is shown. */
  change: (copies: number, password: string) => Promise<void>;
}

/** The agent writes its state every few seconds (it is not a change of data, so no live notice arrives): it is polled. */
export function useHighAvailability(): HighAvailability {
  const [state, setState] = useState<HighAvailabilityState | null>(null);
  const [failed, setFailed] = useState(false);
  const latest = useLatestRequest();
  const load = useCallback(async () => {
    const isLatest = latest();
    try {
      const fresh = await configService.getHighAvailability();
      if (!isLatest()) return;
      setState(fresh);
      setFailed(false);
    } catch {
      if (isLatest()) setFailed(true);
    }
  }, [latest]);
  useEffect(() => { void Promise.resolve().then(load); }, [load]);
  useLiveRefresh(load, { resources: ['gov/ha'] });
  const pending = state?.pending ?? false;
  useEffect(() => {
    const id = window.setInterval(() => { void load(); }, pending ? POLL_PENDING_MS : POLL_IDLE_MS);
    return () => window.clearInterval(id);
  }, [load, pending]);

  const change = useCallback(async (copies: number, password: string) => {
    const isLatest = latest();
    const requested = await configService.setHighAvailability(copies, password);
    if (isLatest()) setState(requested);
  }, [latest]);

  return { state, failed, change };
}

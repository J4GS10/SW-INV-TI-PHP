import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { useTranslation } from 'react-i18next';

import { useAuth } from '../context/auth-context';
import { useUnsavedChanges } from './useUnsavedChanges';
import { type DraftLookup, draftKey, loadDraft, purgeExpiredDrafts, removeDraft, saveDraft, stripSecrets } from '../utils/formDraft';

export const DRAFT_SAVE_DELAY_MS = 600;

export interface FormDraftOptions<T> {
  /** Stable form name, e.g. 'goods-receipt' or 'asset'. */
  form: string;
  /** Record being edited (its id); omitted for a new one. */
  record?: string | number | null;
  /** `row_version` of the record as it was opened: a draft written over another version is offered with a warning. */
  base?: number;
  /** Raise it when the shape of the form changes: older drafts are then discarded with a notice. */
  version: number;
  /** Current values of the form; they must be serialisable. */
  values: T;
  /** Only what the user changed is worth a draft. */
  dirty: boolean;
  /** False while the dialog is closed. Defaults to true (a page). */
  active?: boolean;
  /** Field names that must never be stored, besides the usual secrets. */
  secretFields?: readonly string[];
  /** Puts the draft back into the form. */
  onRestore: (values: T) => void;
  /** Ask before leaving the page (closing the tab or following a link) while there is unsaved work. Default true. */
  warnOnLeave?: boolean;
}

export interface FormDraft {
  /** Draft waiting for the user to continue or discard it. */
  pending: { savedAt: number; /** Somebody else saved the record after the draft was written. */ stale: boolean } | null;
  /** An old draft was dropped because it expired or the form changed. */
  outdated: boolean;
  restore: () => void;
  discard: () => void;
  /** Call it after a successful save: removes the draft and stops saving until the form is clean or closed. */
  clear: () => void;
  dismissOutdated: () => void;
}

/**
 * Keeps what the user is typing in localStorage, per user and form, so that a reload, an expired session,
 * a closed dialog or a network failure does not lose it.
 */
export function useFormDraft<T>({ form, record, base, version, values, dirty, active = true, secretFields, onRestore, warnOnLeave = true }: FormDraftOptions<T>): FormDraft {
  const { t } = useTranslation();
  const { user } = useAuth();
  const key = user ? draftKey(user.sub, form, record) : null;
  useUnsavedChanges(warnOnLeave && active && dirty, t('common.unsaved_leave'));
  const suspended = useRef(false);
  const restoreRef = useRef(onRestore);
  useEffect(() => { restoreRef.current = onRestore; });

  // Look for a draft when the form opens (or the record / user changes); reading again on every
  // opening is what lets a dialog closed to go and create something offer its draft when reopened.
  const lookupKey = active && key ? key : null;
  const lookup = useMemo<DraftLookup<T>>(() => (lookupKey ? loadDraft<T>(lookupKey, version) : { status: 'none' }), [lookupKey, version]);
  // What the user already answered about this lookup (continue, discard, close the notice).
  const [settled, setSettled] = useState({ pending: false, outdated: false });
  const [seen, setSeen] = useState(lookup);
  if (seen !== lookup) {
    setSeen(lookup);
    setSettled({ pending: false, outdated: false });
  }
  const pending = lookup.status === 'found' && !settled.pending ? { savedAt: lookup.draft.at, data: lookup.draft.data, stale: base !== undefined && lookup.draft.base !== base } : null;
  const outdated = lookup.status === 'outdated' && !settled.outdated;

  useEffect(() => {
    if (lookupKey) purgeExpiredDrafts();
    else suspended.current = false;
  }, [lookupKey]);

  useEffect(() => {
    if (!dirty) suspended.current = false;
  }, [dirty]);

  // Serialised on every render: react-hook-form's watch() may hand back the same (mutated) object.
  const serialised = JSON.stringify(stripSecrets(values, secretFields ?? []));

  const waiting = pending !== null;
  useEffect(() => {
    if (!lookupKey || !dirty || waiting || suspended.current) return undefined;
    const timer = window.setTimeout(() => {
      if (!suspended.current) saveDraft(lookupKey, version, JSON.parse(serialised) as T, Date.now(), base);
    }, DRAFT_SAVE_DELAY_MS);
    return () => window.clearTimeout(timer);
  }, [lookupKey, dirty, waiting, serialised, version, base]);

  const pendingData = pending?.data;
  const restore = useCallback(() => {
    if (pendingData === undefined) return;
    restoreRef.current(pendingData);
    setSettled((s) => ({ ...s, pending: true }));
  }, [pendingData]);

  const discard = useCallback(() => {
    if (key) removeDraft(key);
    setSettled((s) => ({ ...s, pending: true }));
  }, [key]);

  const clear = useCallback(() => {
    suspended.current = true;
    if (key) removeDraft(key);
    setSettled((s) => ({ ...s, pending: true }));
  }, [key]);

  const dismissOutdated = useCallback(() => setSettled((s) => ({ ...s, outdated: true })), []);

  return { pending: pending ? { savedAt: pending.savedAt, stale: pending.stale } : null, outdated, restore, discard, clear, dismissOutdated };
}

/** Forgets a form's draft from outside the form (e.g. the dialog that wraps it, when the user chooses «Discard»). */
export function useDraftRemover(form: string, record?: string | number | null): () => void {
  const { user } = useAuth();
  const key = user ? draftKey(user.sub, form, record) : null;
  return useCallback(() => { if (key) removeDraft(key); }, [key]);
}

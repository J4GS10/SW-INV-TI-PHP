import { useEffect, useState } from 'react';

/** Characters needed before searching: with one letter the server would send back half the register. */
export const MIN_SEARCH_LENGTH = 2;
const DEBOUNCE_MS = 250;

/**
 * Options for a search box that are looked up on the server as the person types, instead of downloading a whole
 * list and filtering it in the browser. Waits a moment between keystrokes and cancels the previous search, so the
 * answer on screen is always the one for the text in the box. The chosen value stays among the options.
 */
export function useServerSearch<T>(
  text: string,
  search: (q: string, signal: AbortSignal) => Promise<T[]>,
  { selected = null, sameAs, enabled = true }: { selected?: T | null; sameAs?: (a: T, b: T) => boolean; enabled?: boolean } = {},
): { options: T[]; loading: boolean } {
  const q = text.trim();
  const active = enabled && q.length >= MIN_SEARCH_LENGTH;
  // What the server answered, and for which text: «loading» is a text whose answer has not arrived yet.
  const [result, setResult] = useState<{ q: string; rows: T[] } | null>(null);

  useEffect(() => {
    if (!active) return undefined;
    const controller = new AbortController();
    const timer = window.setTimeout(() => {
      search(q, controller.signal)
        .then((rows) => { if (!controller.signal.aborted) setResult({ q, rows }); })
        .catch(() => { if (!controller.signal.aborted) setResult({ q, rows: [] }); });
    }, DEBOUNCE_MS);
    return () => { window.clearTimeout(timer); controller.abort(); };
  }, [q, search, active]);

  const found = active ? result?.rows ?? [] : [];
  const loading = active && result?.q !== q;
  const options = selected && !found.some((o) => (sameAs ? sameAs(o, selected) : o === selected)) ? [selected, ...found] : found;
  return { options, loading };
}

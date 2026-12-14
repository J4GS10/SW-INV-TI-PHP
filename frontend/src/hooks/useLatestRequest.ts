import { useCallback, useEffect, useRef } from 'react';

/**
 * Guards a loader against out-of-order responses. Typing a search, changing a filter, flipping pages or a
 * live refresh can start a new request while an older one is still running; if the older one answers last,
 * it would overwrite the table with rows (and a total) that no longer match what is on screen.
 *
 * Call the returned function when a request starts; it gives back `isLatest()`, which stays true only while
 * no newer request has started (and the component is still mounted). Apply results only when it is true.
 *
 * A write whose response replaces what is on screen (closing a month, closing a count) must call it too:
 * otherwise a load still in flight answers after the write and puts back the state from before it.
 */
export const useLatestRequest = () => {
  const counter = useRef(0);
  useEffect(() => () => { counter.current += 1; }, []);

  return useCallback(() => {
    counter.current += 1;
    const id = counter.current;
    return () => id === counter.current;
  }, []);
};

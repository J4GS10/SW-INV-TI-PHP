import { renderHook } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { useLatestRequest } from './useLatestRequest';

describe('useLatestRequest', () => {
  it('only the most recent request may apply its result', () => {
    const { result } = renderHook(() => useLatestRequest());
    const first = result.current();
    expect(first()).toBe(true);
    const second = result.current();
    expect(first()).toBe(false);
    expect(second()).toBe(true);
  });

  it('nothing applies after the component unmounts', () => {
    const { result, unmount } = renderHook(() => useLatestRequest());
    const pending = result.current();
    unmount();
    expect(pending()).toBe(false);
  });

  it('keeps the same function across renders, so loaders do not re-run', () => {
    const { result, rerender } = renderHook(() => useLatestRequest());
    const before = result.current;
    rerender();
    expect(result.current).toBe(before);
  });
});

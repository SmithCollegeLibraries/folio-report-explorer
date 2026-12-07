import { act, cleanup, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { TableDetail } from '../types';
import { useTableLinkStatus } from './useTableLinkStatus';

const emptyDetails: Record<string, TableDetail> = {};
const noErrors: Record<string, string> = {};

describe('useTableLinkStatus', () => {
  beforeEach(() => vi.useFakeTimers());

  afterEach(() => {
    cleanup();
    vi.useRealTimers();
  });

  it('reports pending, timed out, loaded and failed detail requests', async () => {
    const { result, rerender } = renderHook((props: {
      selectedTables: string[];
      details: Record<string, TableDetail>;
      errors: Record<string, string>;
    }) => useTableLinkStatus(props.selectedTables, props.details, props.errors), {
      initialProps: { selectedTables: ['instance'], details: emptyDetails, errors: noErrors },
    });

    expect(result.current.instance).toBe('loading');
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000); });
    expect(result.current.instance).toBe('still-loading');

    rerender({
      selectedTables: ['instance'],
      details: {
        instance: { relationships: { parents: [], children: [] } } as unknown as TableDetail,
      },
      errors: noErrors,
    });
    expect(result.current.instance).toBe('loaded');

    rerender({
      selectedTables: ['instance'],
      details: emptyDetails,
      errors: { instance: 'Could not load details for instance.' },
    });
    expect(result.current.instance).toBe('failed');
  });

  it('clears a removed table and starts a fresh timer when it is added again', async () => {
    const { result, rerender } = renderHook((selectedTables: string[]) => (
      useTableLinkStatus(selectedTables, emptyDetails, noErrors)
    ), { initialProps: ['instance'] });

    await act(async () => { await vi.advanceTimersByTimeAsync(9_000); });
    rerender([]);
    expect(result.current).toEqual({});

    rerender(['instance']);
    expect(result.current.instance).toBe('loading');
    await act(async () => { await vi.advanceTimersByTimeAsync(1_000); });
    expect(result.current.instance).toBe('loading');
    await act(async () => { await vi.advanceTimersByTimeAsync(9_000); });
    expect(result.current.instance).toBe('still-loading');
  });
});

import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { fetchQueryHistory } from '../api/client';
import type { HistoryItem, HistoryResponse } from '../types';
import { useHistoryData } from './useHistoryData';

vi.mock('../api/client', () => ({
  fetchQueryHistory: vi.fn(),
}));

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}

function historyItem(jobId: string): HistoryItem {
  return {
    jobId,
    name: null,
    status: 'completed',
    sql: 'SELECT 1',
    source: 'query',
    dataSource: 'inventory',
    progressMessage: null,
    rowCount: 1,
    executionTimeMs: 10,
    errorMessage: null,
    createdAt: '2026-07-19T10:00:00Z',
    startedAt: '2026-07-19T10:00:01Z',
    completedAt: '2026-07-19T10:00:02Z',
    runBy: 'tester',
    canDelete: true,
  };
}

function historyResponse(items: HistoryItem[]): HistoryResponse {
  return { items, total: items.length, offset: 0, limit: 50 };
}

describe('useHistoryData load generations', () => {
  afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
  });

  it('ignores an invalidated response and applies the next load', async () => {
    const loadA = deferred<HistoryResponse>();
    const loadB = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory)
      .mockReturnValueOnce(loadA.promise)
      .mockReturnValueOnce(loadB.promise);

    const { result } = renderHook(() => useHistoryData());

    act(() => {
      result.current.invalidateLoads();
    });
    await act(async () => {
      loadA.resolve(historyResponse([historyItem('deleted-job')]));
      await loadA.promise;
    });

    expect(result.current.items).toEqual([]);

    let nextLoad!: Promise<void>;
    act(() => {
      nextLoad = result.current.load();
    });
    await act(async () => {
      loadB.resolve(historyResponse([historyItem('current-job')]));
      await nextLoad;
    });

    expect(result.current.items.map((item) => item.jobId)).toEqual(['current-job']);
    expect(result.current.total).toBe(1);
  });

  it('settles loading when the active request is invalidated without a replacement load', async () => {
    const activeLoad = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory).mockReturnValue(activeLoad.promise);

    const { result } = renderHook(() => useHistoryData());

    expect(result.current.loading).toBe(true);

    act(() => {
      result.current.invalidateLoads();
    });

    expect(result.current.loading).toBe(false);

    await act(async () => {
      activeLoad.resolve(historyResponse([historyItem('stale-job')]));
      await activeLoad.promise;
    });

    expect(result.current.loading).toBe(false);
    expect(result.current.items).toEqual([]);
  });

  it('does not let an older request clear newer loading or error state', async () => {
    const loadA = deferred<HistoryResponse>();
    const loadB = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory)
      .mockReturnValueOnce(loadA.promise)
      .mockReturnValueOnce(loadB.promise);

    const { result } = renderHook(() => useHistoryData());

    let nextLoad!: Promise<void>;
    act(() => {
      nextLoad = result.current.load();
    });
    await act(async () => {
      loadA.resolve(historyResponse([historyItem('stale-job')]));
      await loadA.promise;
    });

    expect(result.current.loading).toBe(true);
    expect(result.current.items).toEqual([]);

    await act(async () => {
      loadB.reject({ response: { data: { error: 'Newest load failed' } } });
      await nextLoad;
    });

    expect(result.current.loading).toBe(false);
    expect(result.current.error).toBe('Newest load failed');
    expect(result.current.items).toEqual([]);
  });

  it('preserves a newer error when an older successful request finishes last', async () => {
    const loadA = deferred<HistoryResponse>();
    const loadB = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory)
      .mockReturnValueOnce(loadA.promise)
      .mockReturnValueOnce(loadB.promise);

    const { result } = renderHook(() => useHistoryData());

    let nextLoad!: Promise<void>;
    act(() => {
      nextLoad = result.current.load();
    });
    await act(async () => {
      loadB.reject({ response: { data: { error: 'Newest load failed' } } });
      await nextLoad;
    });

    expect(result.current.error).toBe('Newest load failed');

    await act(async () => {
      loadA.resolve(historyResponse([historyItem('stale-job')]));
      await loadA.promise;
    });

    expect(result.current.error).toBe('Newest load failed');
    expect(result.current.items).toEqual([]);
  });
});

describe('useHistoryData grouped active polling', () => {
  it('keeps polling a completed representative while any grouped member is active', async () => {
    vi.useFakeTimers();
    const groupedCompletedRepresentative = {
      ...historyItem('completed-representative'),
      activeRunCount: 1,
    } as HistoryItem;
    vi.mocked(fetchQueryHistory).mockResolvedValue(historyResponse([groupedCompletedRepresentative]));

    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); });

    expect(result.current.hasActive).toBe(true);
    expect(fetchQueryHistory).toHaveBeenCalledTimes(1);

    await act(async () => {
      await vi.advanceTimersByTimeAsync(5000);
    });

    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);
  });
});

describe('useHistoryData applied search and source', () => {
  afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
  });

  it('debounces text on page two and uses the applied query for silent refresh', async () => {
    vi.useFakeTimers();
    const activeItem = { ...historyItem('active-job'), status: 'running' as const };
    vi.mocked(fetchQueryHistory).mockResolvedValue(historyResponse([activeItem]));
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });

    act(() => result.current.setOffset(50));
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 50, 'all', false);
    vi.clearAllMocks();

    await act(async () => { await vi.advanceTimersByTimeAsync(4500); });
    expect(fetchQueryHistory).not.toHaveBeenCalled();
    act(() => result.current.handleSearchChange('reference'));
    await act(async () => { await vi.advanceTimersByTimeAsync(150); });
    act(() => result.current.handleSearchChange('reference question'));
    await act(async () => { await vi.advanceTimersByTimeAsync(299); });
    expect(fetchQueryHistory).not.toHaveBeenCalled();

    await act(async () => { await vi.advanceTimersByTimeAsync(1); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'reference question');
    expect(fetchQueryHistory).toHaveBeenCalledTimes(1);
    await act(async () => { await vi.advanceTimersByTimeAsync(200); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'reference question');
    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);
  });

  it('applies source immediately with the draft and cancels its search timer', async () => {
    vi.useFakeTimers();
    vi.mocked(fetchQueryHistory).mockResolvedValue(historyResponse([]));
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });

    act(() => result.current.handleSearchChange('reference question'));
    act(() => result.current.handleSourceFilterChange('nl'));
    await act(async () => { await Promise.resolve(); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'reference question', 'nl');
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);

    act(() => result.current.handleSearchChange('discarded text'));
    act(() => result.current.handleSearchChange(''));
    await act(async () => { await vi.advanceTimersByTimeAsync(299); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);
    await act(async () => { await vi.advanceTimersByTimeAsync(1); await Promise.resolve(); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, undefined, 'nl');
    expect(fetchQueryHistory).toHaveBeenCalledTimes(3);

    act(() => result.current.handleSearchChange('typed query'));
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'typed query', 'nl');
    expect(fetchQueryHistory).toHaveBeenCalledTimes(4);
    act(() => result.current.handleSearchChange('pending query'));
    act(() => result.current.handleSearchClear());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, undefined, 'nl');
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(5);
  });

  it('applies status and Mine immediately with pending text and cancels each debounce', async () => {
    vi.useFakeTimers();
    vi.mocked(fetchQueryHistory).mockResolvedValue(historyResponse([]));
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });
    vi.clearAllMocks();

    act(() => result.current.handleSearchChange('failed report'));
    act(() => result.current.handleTabChange('failed'));
    await act(async () => { await Promise.resolve(); await Promise.resolve(); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'failed', false, 'failed report');
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(1);

    act(() => result.current.handleSearchChange('mine report'));
    act(() => result.current.handleMineOnlyChange(true));
    await act(async () => { await Promise.resolve(); await Promise.resolve(); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'failed', true, 'mine report');
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);
  });

  it('treats whitespace-only draft text as no active query', async () => {
    vi.useFakeTimers();
    vi.mocked(fetchQueryHistory).mockResolvedValue(historyResponse([]));
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });

    act(() => result.current.handleSearchChange(' \t\u0085  '));
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(result.current.appliedQuery).toBe('');
    expect(result.current.hasActiveFilter).toBe(false);
    expect(fetchQueryHistory).toHaveBeenCalledTimes(1);
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false);
  });

  it('does not let a silent poll invalidate a filtered request that crosses the five-second tick', async () => {
    vi.useFakeTimers();
    const activeItem = { ...historyItem('active-job'), status: 'running' as const };
    const filteredItem = { ...historyItem('filtered-result'), status: 'running' as const };
    const filteredResponse = deferred<HistoryResponse>();
    const silentResponse = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory)
      .mockResolvedValueOnce(historyResponse([activeItem]))
      .mockReturnValueOnce(filteredResponse.promise)
      .mockReturnValueOnce(silentResponse.promise);
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });
    expect(result.current.hasActive).toBe(true);

    act(() => result.current.handleSearchChange('needle'));
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(result.current.filterLoadPending).toBe(true);
    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);

    await act(async () => { await vi.advanceTimersByTimeAsync(4700); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(2);
    expect(result.current.filterLoadPending).toBe(true);

    await act(async () => {
      filteredResponse.resolve(historyResponse([filteredItem]));
      await filteredResponse.promise;
    });
    expect(result.current.items.map((item) => item.jobId)).toEqual(['filtered-result']);
    expect(result.current.filterLoadPending).toBe(false);

    await act(async () => { await vi.advanceTimersByTimeAsync(5000); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(3);
    expect(result.current.filterLoadPending).toBe(false);
    await act(async () => {
      silentResponse.resolve(historyResponse([filteredItem]));
      await silentResponse.promise;
    });
    expect(result.current.filterLoadPending).toBe(false);
  });

  it('limits the applied browser query to 200 characters', async () => {
    vi.useFakeTimers();
    vi.mocked(fetchQueryHistory).mockResolvedValue(historyResponse([]));
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });

    act(() => result.current.handleSearchChange('x'.repeat(201)));
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'x'.repeat(200));
  });

  it.each(['success', 'error'] as const)('discards an older filtered %s response when it settles last', async (outcome) => {
    vi.useFakeTimers();
    const oldResponse = deferred<HistoryResponse>();
    const newResponse = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory)
      .mockResolvedValueOnce(historyResponse([]))
      .mockReturnValueOnce(oldResponse.promise)
      .mockReturnValueOnce(newResponse.promise);
    const { result } = renderHook(() => useHistoryData());
    await act(async () => { await Promise.resolve(); await Promise.resolve(); await Promise.resolve(); });

    act(() => result.current.handleSearchChange('older query'));
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    act(() => result.current.handleSearchChange('newer query'));
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });

    await act(async () => {
      newResponse.resolve(historyResponse([historyItem('newer-result')]));
      await newResponse.promise;
    });
    await act(async () => {
      if (outcome === 'success') {
        oldResponse.resolve(historyResponse([historyItem('older-result')]));
        await oldResponse.promise;
      } else {
        oldResponse.reject({ response: { data: { error: 'Old search failed' } } });
        await oldResponse.promise.catch(() => undefined);
      }
    });

    expect(result.current.appliedQuery).toBe('newer query');
    expect(result.current.items.map((item) => item.jobId)).toEqual(['newer-result']);
    expect(result.current.error).toBeNull();
    expect(result.current.filterLoadPending).toBe(false);
  });
});

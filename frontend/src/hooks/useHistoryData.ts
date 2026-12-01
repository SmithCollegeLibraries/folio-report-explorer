import { useState, useEffect, useCallback, useRef } from 'react';
import { checkJobStatus, fetchQueryHistory } from '../api/client';
import { fetchHistoryItem } from '../api/history';
import type { HistoryItem, HistoryResponse } from '../types';

const PAGE_LIMIT = 50;
const ACTIVE_STATUSES = ['pending', 'pending_export', 'running', 'cancelling'];

export interface HistoryViewParameters {
  offset: number;
  statusTab: string;
  mineOnly: boolean;
  q: string;
  source: string;
}

export interface UseHistoryDataReturn {
  items: HistoryItem[];
  setItems: React.Dispatch<React.SetStateAction<HistoryItem[]>>;
  total: number;
  setTotal: React.Dispatch<React.SetStateAction<number>>;
  offset: number;
  setOffset: React.Dispatch<React.SetStateAction<number>>;
  loading: boolean;
  error: string | null;
  setError: React.Dispatch<React.SetStateAction<string | null>>;
  statusTab: string;
  handleTabChange: (tab: string) => void;
  mineOnly: boolean;
  handleMineOnlyChange: (mineOnly: boolean) => void;
  search: string;
  handleSearchChange: (search: string) => void;
  handleSearchClear: () => void;
  sourceFilter: string;
  handleSourceFilterChange: (source: string) => void;
  appliedQuery: string;
  appliedSource: string;
  hasActiveFilter: boolean;
  filterLoadPending: boolean;
  filterLoadFailed: boolean;
  hasActive: boolean;
  load: (silent?: boolean, onLoaded?: (total: number) => void) => Promise<void>;
  invalidateLoads: () => void;
  getLatestViewParameters: () => HistoryViewParameters;
  limit: number;
  totalPages: number;
  currentPage: number;
  expandedErrors: Set<string>;
  toggleExpandError: (jobId: string) => void;
  deepLinkItem: HistoryItem | null;
  deepLinkError: string | null;
  deepLinkPolled: boolean;
  deepLinkLoading: boolean;
  refreshSequence: number;
}

/**
 * Manages history data fetching, pagination, tab state, and auto-refresh.
 * Auto-refreshes every 5 s whenever the current page has pending/running jobs.
 */
export function useHistoryData(jobId?: string): UseHistoryDataReturn {
  const [items, setItems] = useState<HistoryItem[]>([]);
  const [total, setTotal] = useState(0);
  const [offset, setOffsetState] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [statusTab, setStatusTab] = useState<string>('all');
  const [mineOnly, setMineOnly] = useState(false);
  const [search, setSearchState] = useState('');
  const [sourceFilter, setSourceFilter] = useState('');
  const [appliedQuery, setAppliedQuery] = useState('');
  const [appliedSource, setAppliedSource] = useState('');
  const [filterLoadPending, setFilterLoadPending] = useState(false);
  const [filterLoadFailed, setFilterLoadFailed] = useState(false);
  const [expandedErrors, setExpandedErrors] = useState<Set<string>>(new Set());
  const [deepLinkItem, setDeepLinkItem] = useState<HistoryItem | null>(null);
  const [deepLinkError, setDeepLinkError] = useState<string | null>(null);
  const [deepLinkLoading, setDeepLinkLoading] = useState(false);
  const [deepLinkPolled, setDeepLinkPolled] = useState(false);
  const [refreshSequence, setRefreshSequence] = useState(0);
  const loadGenerationRef = useRef(0);
  const activeRequestRef = useRef<{ viewKey: string; generation: number } | null>(null);
  const searchTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  const deepLinkJobRef = useRef<string | undefined>(jobId);
  const deepLinkFetchedRef = useRef<string | null>(null);
  const latestViewParametersRef = useRef<HistoryViewParameters>({
    offset,
    statusTab,
    mineOnly,
    q: appliedQuery,
    source: appliedSource,
  });

  latestViewParametersRef.current = { offset, statusTab, mineOnly, q: appliedQuery, source: appliedSource };

  const beginViewChange = useCallback((view: HistoryViewParameters) => {
    loadGenerationRef.current += 1;
    setLoading(true);
    setError(null);
    const filtered = Boolean(view.q || view.source);
    setFilterLoadPending(filtered);
    setFilterLoadFailed(false);
  }, []);

  const cancelSearchDebounce = useCallback(() => {
    if (searchTimerRef.current) clearTimeout(searchTimerRef.current);
    searchTimerRef.current = null;
  }, []);

  const applyFilters = useCallback((nextSearch: string, nextSource: string) => {
    const q = Array.from(nextSearch.replace(/^[\s\u0085]+|[\s\u0085]+$/gu, '')).slice(0, 200).join('');
    const current = latestViewParametersRef.current;
    if (current.q === q && current.source === nextSource) return;
    const next = { ...current, q, source: nextSource, offset: 0 };
    latestViewParametersRef.current = next;
    beginViewChange(next);
    setAppliedQuery(q);
    setAppliedSource(nextSource);
    setOffsetState(0);
  }, [beginViewChange]);

  const handleSearchChange = useCallback((nextSearch: string) => {
    setSearchState(nextSearch);
    cancelSearchDebounce();
    searchTimerRef.current = setTimeout(() => {
      searchTimerRef.current = null;
      applyFilters(nextSearch, latestViewParametersRef.current.source);
    }, 300);
  }, [applyFilters, cancelSearchDebounce]);

  const handleSearchClear = useCallback(() => {
    cancelSearchDebounce();
    setSearchState('');
    applyFilters('', latestViewParametersRef.current.source);
  }, [applyFilters, cancelSearchDebounce]);

  const handleSourceFilterChange = useCallback((nextSource: string) => {
    setSourceFilter(nextSource);
    cancelSearchDebounce();
    applyFilters(search, nextSource);
  }, [applyFilters, cancelSearchDebounce, search]);

  useEffect(() => () => cancelSearchDebounce(), [cancelSearchDebounce]);

  const setOffset = useCallback<React.Dispatch<React.SetStateAction<number>>>((nextOffset) => {
    const previousOffset = latestViewParametersRef.current.offset;
    const resolvedOffset = typeof nextOffset === 'function'
      ? nextOffset(previousOffset)
      : nextOffset;
    if (resolvedOffset === previousOffset) return;
    const nextView = {
      ...latestViewParametersRef.current,
      offset: resolvedOffset,
    };
    latestViewParametersRef.current = nextView;
    beginViewChange(nextView);
    setOffsetState(resolvedOffset);
  }, [beginViewChange]);

  const getLatestViewParameters = useCallback(
    () => ({ ...latestViewParametersRef.current }),
    [],
  );

  const invalidateLoads = useCallback(() => {
    loadGenerationRef.current += 1;
    setLoading(false);
    setFilterLoadPending(false);
  }, []);

  const load = useCallback(async (silent = false, onLoaded?: (total: number) => void) => {
    const view = latestViewParametersRef.current;
    const viewKey = JSON.stringify(view);
    const activeRequest = activeRequestRef.current;
    if (silent && activeRequest?.viewKey === viewKey && activeRequest.generation === loadGenerationRef.current) return;
    const generation = ++loadGenerationRef.current;
    const request = { viewKey, generation };
    activeRequestRef.current = request;
    const filtered = Boolean(view.q || view.source);
    if (!silent) {
      setFilterLoadPending(filtered);
      setFilterLoadFailed(false);
      setLoading(true);
    }
    try {
      let data: HistoryResponse;
      if (view.q && view.source) {
        data = await fetchQueryHistory(PAGE_LIMIT, view.offset, view.statusTab, view.mineOnly, view.q, view.source);
      } else if (view.q) {
        data = await fetchQueryHistory(PAGE_LIMIT, view.offset, view.statusTab, view.mineOnly, view.q);
      } else if (view.source) {
        data = await fetchQueryHistory(PAGE_LIMIT, view.offset, view.statusTab, view.mineOnly, undefined, view.source);
      } else {
        data = await fetchQueryHistory(PAGE_LIMIT, view.offset, view.statusTab, view.mineOnly);
      }
      if (generation !== loadGenerationRef.current) return;
      setItems(data.items);
      setTotal(data.total);
      setRefreshSequence((sequence) => sequence + 1);
      setError(null);
      setFilterLoadPending(false);
      setFilterLoadFailed(false);
      onLoaded?.(data.total);
    } catch (e: any) {
      if (generation !== loadGenerationRef.current) return;
      setError(e.response?.data?.error || 'Failed to load history');
      if (!silent) {
        setFilterLoadPending(false);
        setFilterLoadFailed(filtered);
      }
    } finally {
      if (activeRequestRef.current === request) activeRequestRef.current = null;
      if (generation === loadGenerationRef.current) setLoading(false);
    }
  }, []);

  useEffect(() => { load(); }, [load, offset, statusTab, mineOnly, appliedQuery, appliedSource]);

  const hasActive = items.some((i) => (
    i.status === 'pending'
    || i.status === 'pending_export'
    || i.status === 'running'
    || i.status === 'cancelling'
  )) || items.some((item) => (item.activeRunCount ?? 0) > 0);

  // Auto-refresh while there are active jobs on this page
  useEffect(() => {
    if (!hasActive) return;
    const timer = setInterval(() => { load(true); }, 5000);
    return () => clearInterval(timer);
  }, [hasActive, load]);

  useEffect(() => {
    if (deepLinkJobRef.current !== jobId) {
      deepLinkJobRef.current = jobId;
      deepLinkFetchedRef.current = null;
      setDeepLinkItem(null);
      setDeepLinkError(null);
      setDeepLinkPolled(false);
    }
    if (!jobId) return;
    const visibleItem = items.find((item) => item.jobId === jobId);
    if (visibleItem) {
      setDeepLinkItem(visibleItem);
      setDeepLinkError(null);
      deepLinkFetchedRef.current = jobId;
      return;
    }
    if (deepLinkFetchedRef.current === jobId) return;
    deepLinkFetchedRef.current = jobId;
    setDeepLinkLoading(true);
    fetchHistoryItem(jobId).then((item) => {
      if (deepLinkJobRef.current === jobId) {
        setDeepLinkItem(item);
        setDeepLinkError(null);
      }
    }).catch((e: any) => {
      if (deepLinkJobRef.current === jobId) {
        setDeepLinkError(e.response?.status === 404
          ? 'This history entry no longer exists'
          : e.response?.data?.error || 'Failed to load history entry');
      }
    }).finally(() => {
      if (deepLinkJobRef.current === jobId) setDeepLinkLoading(false);
    });
  }, [jobId, items, loading]);

  useEffect(() => {
    if (!deepLinkItem || !ACTIVE_STATUSES.includes(deepLinkItem.status)) return;
    let active = true;
    let timer: ReturnType<typeof setTimeout> | null = null;
    const poll = async () => {
      try {
        const status = await checkJobStatus(deepLinkItem.jobId);
        if (active) {
          setDeepLinkPolled(true);
          setDeepLinkItem((item) => item ? {
            ...item,
            status: status.status,
            progressMessage: status.progressMessage,
            errorMessage: status.error ?? item.errorMessage,
            rowCount: status.rowCount ?? item.rowCount,
            executionTimeMs: status.executionTimeMs ?? item.executionTimeMs,
            startedAt: status.startedAt ?? item.startedAt,
            completedAt: status.completedAt ?? item.completedAt,
          } : item);
          if (ACTIVE_STATUSES.includes(status.status)) timer = setTimeout(() => { void poll(); }, 2000);
        }
      } catch (e: any) {
        if (!active) return;
        if (e.response?.status === 404) {
          setDeepLinkItem(null);
          setDeepLinkError('This history entry no longer exists');
        } else {
          timer = setTimeout(() => { void poll(); }, 2000);
        }
      }
    };
    void poll();
    return () => { active = false; if (timer) clearTimeout(timer); };
  }, [deepLinkItem?.jobId]);

  const handleTabChange = useCallback((tab: string) => {
    cancelSearchDebounce();
    applyFilters(search, sourceFilter);
    const current = latestViewParametersRef.current;
    const next = { ...current, statusTab: tab, offset: 0 };
    if (current.statusTab !== tab || current.offset !== 0) beginViewChange(next);
    latestViewParametersRef.current = next;
    setStatusTab(tab);
    setOffsetState(0);
    if (tab !== 'failed') setExpandedErrors(new Set());
  }, [applyFilters, beginViewChange, cancelSearchDebounce, search, sourceFilter]);

  const handleMineOnlyChange = useCallback((next: boolean) => {
    cancelSearchDebounce();
    applyFilters(search, sourceFilter);
    const current = latestViewParametersRef.current;
    const nextView = { ...current, mineOnly: next, offset: 0 };
    if (current.mineOnly !== next || current.offset !== 0) beginViewChange(nextView);
    latestViewParametersRef.current = nextView;
    setMineOnly(next);
    setOffsetState(0);
  }, [applyFilters, beginViewChange, cancelSearchDebounce, search, sourceFilter]);

  // Auto-expand error rows when the Failed tab loads
  useEffect(() => {
    if (statusTab === 'failed') {
      setExpandedErrors(new Set(items.filter((i) => i.errorMessage).map((i) => i.jobId)));
    }
  }, [statusTab, items]);

  const toggleExpandError = useCallback((jobId: string) => {
    setExpandedErrors((prev) => {
      const next = new Set(prev);
      if (next.has(jobId)) next.delete(jobId); else next.add(jobId);
      return next;
    });
  }, []);

  const totalPages = Math.ceil(total / PAGE_LIMIT);
  const currentPage = Math.floor(offset / PAGE_LIMIT) + 1;

  return {
    items, setItems,
    total, setTotal,
    offset, setOffset,
    loading,
    error, setError,
    statusTab, handleTabChange,
    mineOnly, handleMineOnlyChange,
    search, handleSearchChange, handleSearchClear, sourceFilter, handleSourceFilterChange,
    appliedQuery, appliedSource, hasActiveFilter: Boolean(appliedQuery || appliedSource),
    filterLoadPending, filterLoadFailed,
    hasActive,
    load, invalidateLoads, getLatestViewParameters,
    limit: PAGE_LIMIT,
    totalPages,
    currentPage,
    expandedErrors, toggleExpandError,
    deepLinkItem, deepLinkError, deepLinkPolled, deepLinkLoading, refreshSequence,
  };
}

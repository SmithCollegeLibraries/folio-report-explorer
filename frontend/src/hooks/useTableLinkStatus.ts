import { useEffect, useRef, useState } from 'react';
import type { TableDetail } from '../types';

export type TableLinkStatus = 'loading' | 'still-loading' | 'failed' | 'loaded';

export function useTableLinkStatus(
  selectedTables: string[],
  tableDetails: Record<string, TableDetail>,
  tableDetailErrors: Record<string, string>,
): Record<string, TableLinkStatus> {
  const [stillLoading, setStillLoading] = useState<Set<string>>(() => new Set());
  const timers = useRef(new Map<string, ReturnType<typeof setTimeout>>());

  useEffect(() => {
    const pending = new Set(selectedTables.filter((table) => (
      !tableDetails[table] && !tableDetailErrors[table]
    )));
    const noLongerPending = new Set(
      [...stillLoading].filter((table) => !pending.has(table)),
    );

    for (const [table, timer] of timers.current) {
      if (!pending.has(table)) {
        clearTimeout(timer);
        timers.current.delete(table);
      }
    }

    if (noLongerPending.size > 0) {
      setStillLoading((current) => new Set(
        [...current].filter((table) => !noLongerPending.has(table)),
      ));
    }

    for (const table of pending) {
      if (timers.current.has(table) || stillLoading.has(table)) continue;
      const timer = setTimeout(() => {
        timers.current.delete(table);
        setStillLoading((current) => new Set(current).add(table));
      }, 10_000);
      timers.current.set(table, timer);
    }
  }, [selectedTables, stillLoading, tableDetails, tableDetailErrors]);

  useEffect(() => () => {
    for (const timer of timers.current.values()) clearTimeout(timer);
    timers.current.clear();
  }, []);

  return Object.fromEntries(selectedTables.map((table) => {
    if (tableDetails[table]) return [table, 'loaded'];
    if (tableDetailErrors[table]) return [table, 'failed'];
    if (stillLoading.has(table)) return [table, 'still-loading'];
    return [table, 'loading'];
  }));
}

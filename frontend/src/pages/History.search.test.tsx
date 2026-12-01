import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { deleteHistoryJob, fetchQueryHistory, renameHistoryJob } from '../api/client';
import type { HistoryItem, HistoryResponse } from '../types';
import History from './History';

vi.mock('../api/client', async () => {
  const actual = await vi.importActual<typeof import('../api/client')>('../api/client');
  return { ...actual, deleteHistoryJob: vi.fn(), fetchQueryHistory: vi.fn(), renameHistoryJob: vi.fn() };
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.clearAllMocks();
});

function historyItem(jobId: string, name: string): HistoryItem {
  return {
    jobId,
    name,
    status: 'completed',
    sql: 'SELECT 1',
    source: 'nl',
    dataSource: 'folio',
    progressMessage: null,
    rowCount: 1,
    executionTimeMs: 10,
    errorMessage: null,
    createdAt: '2026-07-19T10:00:00Z',
    startedAt: null,
    completedAt: '2026-07-19T10:01:00Z',
    runBy: 'synthetic@example.test',
    canDelete: true,
  };
}

function response(items: HistoryItem[], total: number): HistoryResponse {
  return { items, total, offset: 0, limit: 50 };
}

function renderHistory() {
  return render(
    <MemoryRouter initialEntries={['/history']}>
      <Routes><Route path="/history/:jobId?" element={<History />} /></Routes>
    </MemoryRouter>,
  );
}

describe('History server search', () => {
  it('debounces search, shows the server total, clears immediately, and distinguishes filtered empty results', async () => {
    const question = historyItem('question-row', 'Reference collection question');
    vi.mocked(fetchQueryHistory).mockImplementation(async (_limit, _offset, _status, _mine, q, source) => (
      q ? response([question], 12) : source ? response([], 0) : response([], 0)
    ));
    renderHistory();
    expect(await screen.findByText('No queries yet')).toBeInTheDocument();
    vi.useFakeTimers();

    const input = screen.getByPlaceholderText('Search questions, names, SQL or user…');
    fireEvent.change(input, { target: { value: 'reference' } });
    fireEvent.change(input, { target: { value: 'reference question' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(299); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(1);
    await act(async () => { await vi.advanceTimersByTimeAsync(1); await Promise.resolve(); await Promise.resolve(); });

    expect(screen.getByText('Reference collection question')).toBeInTheDocument();
    expect(screen.getByText('12 matches')).toBeInTheDocument();
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'reference question');

    fireEvent.click(screen.getByRole('button', { name: 'Clear search' }));
    await act(async () => { await Promise.resolve(); await Promise.resolve(); });
    expect(screen.getByText('No queries yet')).toBeInTheDocument();
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false);

    fireEvent.change(input, { target: { value: ' \t ' } });
    await act(async () => { await vi.advanceTimersByTimeAsync(300); });
    expect(fetchQueryHistory).toHaveBeenCalledTimes(3);
    expect(screen.queryByText(/matches/)).not.toBeInTheDocument();

    fireEvent.change(screen.getByRole('combobox'), { target: { value: 'report' } });
    await act(async () => { await Promise.resolve(); await Promise.resolve(); });
    expect(screen.getByText('No history matches your search.')).toBeInTheDocument();
    expect(screen.getByText('0 matches')).toBeInTheDocument();
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, undefined, 'report');
  });

  it('clears selection and blocks batch delete when a filtered load fails', async () => {
    const pending = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory)
      .mockResolvedValueOnce(response([historyItem('old-row', 'Old matching row')], 1))
      .mockReturnValueOnce(pending.promise);
    renderHistory();

    const row = (await screen.findByText('Old matching row')).closest('tr');
    expect(row).not.toBeNull();
    const checkbox = within(row!).getByTitle('Select for batch delete') as HTMLInputElement;
    fireEvent.click(checkbox);
    expect(screen.getByRole('button', { name: 'Delete selected (1)' })).toBeInTheDocument();

    fireEvent.change(screen.getByPlaceholderText('Search questions, names, SQL or user…'), {
      target: { value: 'new filter' },
    });
    await waitFor(() => expect(fetchQueryHistory).toHaveBeenCalledTimes(2));
    expect(screen.queryByRole('button', { name: /Delete selected/ })).not.toBeInTheDocument();

    await act(async () => {
      pending.reject({ response: { data: { error: 'Search failed' } } });
      await pending.promise.catch(() => undefined);
    });
    expect(await screen.findByText('Search failed')).toBeInTheDocument();
    expect(screen.queryByText('1 match')).not.toBeInTheDocument();

    const staleRow = screen.getByText('Old matching row').closest('tr');
    expect(staleRow).not.toBeNull();
    const staleCheckbox = within(staleRow!).getByTitle('Select for batch delete') as HTMLInputElement;
    expect(staleCheckbox.checked).toBe(false);
    fireEvent.click(staleCheckbox);
    expect(screen.getByRole('button', { name: 'Delete selected (1)' })).toBeDisabled();
    expect(deleteHistoryJob).not.toHaveBeenCalled();
  });

  it('shows the filtered empty state after a successful text-only search with zero rows', async () => {
    vi.mocked(fetchQueryHistory).mockResolvedValue(response([], 0));
    renderHistory();
    expect(await screen.findByText('No queries yet')).toBeInTheDocument();
    fireEvent.change(screen.getByPlaceholderText('Search questions, names, SQL or user…'), {
      target: { value: 'missing question' },
    });
    await waitFor(() => expect(fetchQueryHistory).toHaveBeenCalledTimes(2));
    expect(await screen.findByText('0 matches')).toBeInTheDocument();
    expect(screen.getByText('No history matches your search.')).toBeInTheDocument();
    expect(screen.queryByText('No queries yet')).not.toBeInTheDocument();
  });

  it('does not show the filtered empty state when a text-only search fails', async () => {
    const pending = deferred<HistoryResponse>();
    vi.mocked(fetchQueryHistory).mockResolvedValueOnce(response([], 0)).mockReturnValueOnce(pending.promise);
    renderHistory();
    expect(await screen.findByText('No queries yet')).toBeInTheDocument();
    fireEvent.change(screen.getByPlaceholderText('Search questions, names, SQL or user…'), {
      target: { value: 'missing question' },
    });
    await waitFor(() => expect(fetchQueryHistory).toHaveBeenCalledTimes(2));
    await act(async () => {
      pending.reject({ response: { data: { error: 'Search failed' } } });
      await pending.promise.catch(() => undefined);
    });
    expect(await screen.findByText('Search failed')).toBeInTheDocument();
    expect(screen.queryByText('No history matches your search.')).not.toBeInTheDocument();
  });

  it('reloads the current server view after renaming while search is applied', async () => {
    vi.mocked(fetchQueryHistory).mockResolvedValue(response([historyItem('rename-row', 'Reference question')], 1));
    vi.mocked(renameHistoryJob).mockResolvedValue({ jobId: 'rename-row', name: 'Renamed question' });
    renderHistory();
    const user = userEvent.setup();

    const row = (await screen.findByText('Reference question')).closest('tr');
    expect(row).not.toBeNull();
    fireEvent.change(screen.getByPlaceholderText('Search questions, names, SQL or user…'), {
      target: { value: 'reference' },
    });
    await waitFor(() => expect(fetchQueryHistory).toHaveBeenCalledTimes(2));

    const filteredRow = screen.getByText('Reference question').closest('tr');
    fireEvent.click(within(filteredRow!).getByTitle('Rename'));
    const renameInput = within(filteredRow!).getByPlaceholderText('Query name…');
    await user.clear(renameInput);
    await user.type(renameInput, 'Renamed question');
    await user.keyboard('{Enter}');
    await waitFor(() => expect(renameHistoryJob).toHaveBeenCalledWith('rename-row', 'Renamed question'));
    await waitFor(() => expect(fetchQueryHistory).toHaveBeenCalledTimes(3));
    expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'reference');
  });

  it('clamps a renamed last-page result to page one after it stops matching', async () => {
    const firstPage = Array.from({ length: 50 }, (_, index) => historyItem(`match-${index}`, `Needle question ${index}`));
    const lastPageItem = historyItem('last-match', 'Needle final question');
    let pageTwoLoads = 0;
    vi.mocked(fetchQueryHistory).mockImplementation(async (_limit, offset, _status, _mine, query) => {
      if (!query) return response([], 0);
      if (offset === 50) {
        pageTwoLoads += 1;
        return pageTwoLoads === 1 ? { ...response([lastPageItem], 51), offset: 50 } : { ...response([], 50), offset: 50 };
      }
      return response(firstPage, pageTwoLoads > 1 ? 50 : 51);
    });
    vi.mocked(renameHistoryJob).mockResolvedValue({ jobId: 'last-match', name: 'Renamed question' });
    renderHistory();
    fireEvent.change(screen.getByPlaceholderText('Search questions, names, SQL or user…'), {
      target: { value: 'needle' },
    });
    await waitFor(() => expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'needle'));
    await screen.findByText('Needle question 0');
    await userEvent.setup().click(screen.getByRole('button', { name: 'Next' }));
    await screen.findByText('Needle final question');

    const row = screen.getByText('Needle final question').closest('tr');
    fireEvent.click(within(row!).getByTitle('Rename'));
    const renameInput = within(row!).getByPlaceholderText('Query name…');
    const user = userEvent.setup();
    await user.clear(renameInput);
    await user.type(renameInput, 'Renamed question');
    await user.keyboard('{Enter}');

    await waitFor(() => expect(fetchQueryHistory).toHaveBeenLastCalledWith(50, 0, 'all', false, 'needle'));
    expect(screen.getByText('50 matches')).toBeInTheDocument();
    expect(await screen.findAllByText(/^Needle question \d+$/)).toHaveLength(50);
    expect(screen.queryByText('No history matches your search.')).not.toBeInTheDocument();
  });
});

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason: unknown) => void;
  const promise = new Promise<T>((resolvePromise, rejectPromise) => {
    resolve = resolvePromise;
    reject = rejectPromise;
  });
  return { promise, resolve, reject };
}

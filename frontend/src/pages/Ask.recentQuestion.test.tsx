import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import Ask, { getQuestionForResult } from './Ask';

const apiMocks = vi.hoisted(() => ({
  askNl: vi.fn(),
  submitQuery: vi.fn(),
  fetchQueryReuseCandidate: vi.fn(),
  saveQuery: vi.fn(),
}));

vi.mock('../api/client', () => ({
  askNl: apiMocks.askNl,
  submitQuery: apiMocks.submitQuery,
  fetchQueryReuseCandidate: apiMocks.fetchQueryReuseCandidate,
  saveQuery: apiMocks.saveQuery,
  promoteToReport: vi.fn(),
  submitCorrection: vi.fn(),
  saveCampusPreference: vi.fn().mockResolvedValue(undefined),
  downloadExportCsv: vi.fn(),
  saveClarificationResolution: vi.fn(),
  saveQueryFeedback: vi.fn(),
  replaceQueryFeedback: vi.fn(),
  recordQueryReuseDecision: vi.fn(),
  recordQueryMemorySignal: vi.fn(),
}));

vi.mock('../hooks/useAuth', () => ({
  useAuth: () => ({ user: null, authEnabled: false }),
}));

vi.mock('../hooks/useJobPolling', () => ({
  useJobPolling: () => ({
    job: null,
    results: null,
    isRunning: false,
    error: null,
    cancel: vi.fn(),
    reset: vi.fn(),
    elapsedSeconds: 0,
  }),
}));

vi.mock('../components/ToastProvider', () => ({
  useToast: () => ({ error: vi.fn(), success: vi.fn() }),
}));

vi.mock('../components/SqlPreview', () => ({ default: ({ sql }: { sql: string }) => <pre>{sql}</pre> }));
vi.mock('../components/ResultsTable', () => ({ default: () => null }));
vi.mock('../components/ResultsModal', () => ({ default: () => null }));

function renderAsk() {
  const queryClient = new QueryClient({
    defaultOptions: {
      queries: { retry: false },
      mutations: { retry: false },
    },
  });

  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
        <Ask />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function submitQuestion(question: string) {
  const input = screen.getAllByPlaceholderText('Describe the report you want...')[0];
  fireEvent.change(input, { target: { value: question } });
  fireEvent.keyDown(input, { key: 'Enter', code: 'Enter' });
}

beforeEach(() => {
  const values = new Map<string, string>();
  vi.stubGlobal('localStorage', {
    getItem: (key: string) => values.get(key) ?? null,
    setItem: (key: string, value: string) => values.set(key, value),
    removeItem: (key: string) => values.delete(key),
    clear: () => values.clear(),
  });
  vi.clearAllMocks();
  apiMocks.fetchQueryReuseCandidate.mockResolvedValue({ match: null });
  apiMocks.submitQuery.mockResolvedValue({ jobId: 'synthetic-job', generationId: 'execution-generation' });
  apiMocks.saveQuery.mockResolvedValue({ id: 1, name: 'Synthetic saved query' });
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Ask recent question context', () => {
  it('uses the selected result question for reruns, saving, and follow-ups', async () => {
    apiMocks.askNl
      .mockResolvedValueOnce({ sql: 'SELECT 1', generationId: 'generation-a', dataSource: 'folio' })
      .mockResolvedValueOnce({ sql: 'SELECT 2', generationId: 'generation-b', dataSource: 'folio' })
      .mockResolvedValueOnce({ sql: 'SELECT 3', generationId: 'generation-follow-up', dataSource: 'folio' });

    renderAsk();
    submitQuestion('Question A');
    await waitFor(() => expect(apiMocks.submitQuery).toHaveBeenCalledTimes(1));
    submitQuestion('Question B');
    await waitFor(() => expect(apiMocks.submitQuery).toHaveBeenCalledTimes(2));

    fireEvent.click(await screen.findByRole('button', { name: 'Output SQL' }));
    fireEvent.click(screen.getByRole('button', { name: 'Re-run Query' }));
    await waitFor(() => expect(apiMocks.submitQuery).toHaveBeenCalledTimes(3));
    expect(apiMocks.submitQuery.mock.calls[2][3]).toBe('Question B');

    fireEvent.click(screen.getAllByTitle('Recent questions')[0]);
    fireEvent.click(screen.getAllByRole('button', { name: 'Question A' })[0]);
    fireEvent.change(screen.getAllByPlaceholderText('Describe the report you want...')[0], {
      target: { value: 'Unsubmitted textbox edit' },
    });
    fireEvent.click(screen.getByRole('button', { name: 'Output SQL' }));
    fireEvent.click(screen.getByRole('button', { name: 'Re-run Query' }));
    await waitFor(() => expect(apiMocks.submitQuery).toHaveBeenCalledTimes(4));
    expect(apiMocks.submitQuery.mock.calls[3][3]).toBe('Question A');

    fireEvent.click(screen.getAllByRole('button', { name: /^Save$/ })[0]);
    const questionLine = screen.getByText('Question:').parentElement;
    await waitFor(() => expect(questionLine).toHaveTextContent('Question: Question A'));
    fireEvent.change(screen.getByPlaceholderText('Query name'), { target: { value: 'Synthetic query' } });
    const saveButtons = screen.getAllByRole('button', { name: /^Save$/ });
    fireEvent.click(saveButtons[saveButtons.length - 1]);
    await waitFor(() => expect(apiMocks.saveQuery).toHaveBeenCalledWith(expect.objectContaining({ nlPrompt: 'Question A' })));

    fireEvent.click(screen.getByRole('button', { name: 'Ask follow-up' }));
    submitQuestion('Follow-up question');
    await waitFor(() => expect(apiMocks.askNl).toHaveBeenCalledTimes(3));
    expect(apiMocks.askNl.mock.calls[2][3]).toMatchObject({
      source: 'ask',
      previousPrompt: 'Question A',
    });
  });

  it('falls back to the textbox prompt when no history entry holds the result', () => {
    expect(getQuestionForResult([], { sql: 'SELECT 1' }, 'Textbox question')).toBe('Textbox question');
  });
});

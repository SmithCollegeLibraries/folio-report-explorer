import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { checkJobStatus, deleteSaved, listSaved, promoteToReport, togglePin } from '../api/client';
import { ToastProvider } from '../components/ToastProvider';
import SavedQueries from './SavedQueries';

vi.mock('../api/client', () => ({
  checkJobStatus: vi.fn(),
  deleteSaved: vi.fn(),
  downloadExportCsv: vi.fn(),
  listSaved: vi.fn(),
  promoteToReport: vi.fn(),
  refreshDashboardCard: vi.fn(),
  togglePin: vi.fn(),
}));

const savedQuery = {
  id: 12,
  name: 'Synthetic saved query',
  description: 'Synthetic test fixture',
  generated_sql: 'SELECT 1',
  source: 'builder' as const,
  is_pinned: false,
  is_global: false,
  canEdit: true,
  canDelete: true,
  last_job_id: null,
  created_at: '2026-10-30T12:00:00Z',
  updated_at: '2026-10-30T12:00:00Z',
};

function renderSavedQueries() {
  const queryClient = new QueryClient({
    defaultOptions: {
      queries: { retry: false },
      mutations: { retry: false },
    },
  });

  return render(
    <QueryClientProvider client={queryClient}>
      <ToastProvider>
        <MemoryRouter basename="/fre" initialEntries={["/fre/saved-queries"]} future={{ v7_startTransition: true, v7_relativeSplatPath: true }}>
          <SavedQueries />
        </MemoryRouter>
      </ToastProvider>
    </QueryClientProvider>,
  );
}

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(listSaved).mockResolvedValue([savedQuery]);
  vi.mocked(checkJobStatus).mockResolvedValue({} as Awaited<ReturnType<typeof checkJobStatus>>);
});

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
});

describe('SavedQueries Save as Report state', () => {
  it('keeps the saved-query button disabled as “Saved as report” after creation and prevents another request', async () => {
    vi.mocked(promoteToReport).mockResolvedValue({
      data: { id: 37, slug: 'synthetic-report', name: 'Synthetic report' },
      status: 201,
    });
    renderSavedQueries();

    fireEvent.click(await screen.findByTitle('Save as Report'));

    const button = await screen.findByRole('button', { name: /Saved as report/i });
    expect(button).toBeDisabled();
    fireEvent.click(button);

    expect(promoteToReport).toHaveBeenCalledTimes(1);
    expect(promoteToReport).toHaveBeenCalledWith(savedQuery.id);
  });

  it('shows that the report already exists when the promote response is 200', async () => {
    vi.mocked(promoteToReport).mockResolvedValue({
      data: { id: 37, slug: 'synthetic-report', name: 'Synthetic report' },
      status: 200,
    });
    renderSavedQueries();

    fireEvent.click(await screen.findByTitle('Save as Report'));

    expect(await screen.findByText(/report already exists/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Saved as report/i })).toBeDisabled();
  });

  it('renders the promoted report link under the router basename', async () => {
    vi.mocked(promoteToReport).mockResolvedValue({
      data: { id: 37, slug: 'synthetic-report', name: 'Synthetic report' },
      status: 201,
    });
    renderSavedQueries();

    fireEvent.click(await screen.findByTitle('Save as Report'));

    const link = await screen.findByRole('link', { name: 'View report' });
    expect(link.getAttribute('href')).toMatch(/^\/fre\//);
    expect(link).toHaveAttribute('href', '/fre/reports/37');
  });
});

describe('SavedQueries permissions', () => {
  it.each([
    ['true flags', true, true, true, true],
    ['false flags', false, false, false, false],
    ['missing flags', undefined, undefined, false, false],
    ['independent flags', true, false, true, false],
  ])('shows pin and delete according to explicit permissions: %s', async (_label, canEdit, canDelete, showPin, showDelete) => {
    vi.mocked(listSaved).mockResolvedValue([{ ...savedQuery, canEdit, canDelete }]);
    renderSavedQueries();

    await screen.findByText('Synthetic saved query');
    expect(Boolean(screen.queryByTitle('Pin to Dashboard'))).toBe(showPin);
    expect(Boolean(screen.queryByTitle('Delete saved query'))).toBe(showDelete);
  });

  it.each([
    ['pin', 'change'],
    ['delete', 'delete'],
  ])('reports a denied %s and invalidates saved and pinned queries', async (action, permission) => {
    if (action === 'pin') vi.mocked(togglePin).mockRejectedValue({ response: { status: 403 } });
    else vi.mocked(deleteSaved).mockRejectedValue({ response: { status: 403 } });
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const invalidateQueries = vi.spyOn(queryClient, 'invalidateQueries');
    render(
      <QueryClientProvider client={queryClient}>
        <ToastProvider><MemoryRouter><SavedQueries /></MemoryRouter></ToastProvider>
      </QueryClientProvider>,
    );

    if (action === 'pin') fireEvent.click(await screen.findByTitle('Pin to Dashboard'));
    else {
      vi.spyOn(window, 'confirm').mockReturnValue(true);
      fireEvent.click(await screen.findByTitle('Delete saved query'));
    }

    expect(await screen.findByRole('alert')).toHaveTextContent(`permission to ${permission}`);
    await waitFor(() => {
      expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['savedQueries'] });
      expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['pinnedQueries'] });
    });
  });
});

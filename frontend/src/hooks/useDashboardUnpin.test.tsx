import { cleanup, renderHook, screen, act } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { removeDashboardWidget, togglePin } from '../api/client';
import { ToastProvider } from '../components/ToastProvider';
import type { DashboardItem } from '../types';
import { useDashboardUnpin } from './useDashboardUnpin';

vi.mock('../api/client', () => ({
  removeDashboardWidget: vi.fn(),
  togglePin: vi.fn(),
}));

const dashboardItem: DashboardItem = {
  id: 21,
  name: 'Synthetic dashboard item',
  description: null,
  source: 'builder',
  is_pinned: true,
  is_global: false,
  canEdit: true,
  last_job_id: null,
  created_at: '2026-12-09T12:00:00Z',
  updated_at: '2026-12-09T12:00:00Z',
  source_type: 'personal',
  position: 0,
  display_type: 'table',
  chart_config: null,
};

afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('useDashboardUnpin', () => {
  it('reports a denied pin toggle and refetches pinned queries', async () => {
    vi.mocked(togglePin).mockRejectedValue({ response: { status: 403 } });
    const queryClient = new QueryClient();
    const invalidateQueries = vi.spyOn(queryClient, 'invalidateQueries');
    const onRemoved = vi.fn();
    const wrapper = ({ children }: { children: React.ReactNode }) => (
      <QueryClientProvider client={queryClient}><ToastProvider>{children}</ToastProvider></QueryClientProvider>
    );
    const { result } = renderHook(() => useDashboardUnpin(onRemoved), { wrapper });

    await act(async () => result.current(dashboardItem));

    expect(await screen.findByRole('alert')).toHaveTextContent('permission to unpin');
    expect(invalidateQueries).toHaveBeenCalledWith({ queryKey: ['pinnedQueries'] });
    expect(onRemoved).not.toHaveBeenCalled();
  });

  it('removes a report widget through its widget API despite canEdit being false', async () => {
    const queryClient = new QueryClient();
    const onRemoved = vi.fn();
    const wrapper = ({ children }: { children: React.ReactNode }) => (
      <QueryClientProvider client={queryClient}><ToastProvider>{children}</ToastProvider></QueryClientProvider>
    );
    const { result } = renderHook(() => useDashboardUnpin(onRemoved), { wrapper });

    await act(async () => result.current({
      ...dashboardItem,
      canEdit: false,
      source: 'report',
      query_definition: { widget_template_id: 28 },
    }));

    expect(removeDashboardWidget).toHaveBeenCalledWith(28);
    expect(togglePin).not.toHaveBeenCalled();
    expect(onRemoved).toHaveBeenCalledWith(dashboardItem.id);
  });
});

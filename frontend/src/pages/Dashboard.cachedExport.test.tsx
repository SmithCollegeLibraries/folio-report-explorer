import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { checkJobStatus, refreshDashboardCard } from '../api/client';
import type { DashboardItem, JobStatusResponse } from '../types';
import { DashboardCard } from './Dashboard';

vi.mock('../api/client', () => ({
  cancelJob: vi.fn(),
  checkJobStatus: vi.fn(),
  fetchDashboard: vi.fn(),
  fetchDashboardWidgets: vi.fn(),
  hideDashboardItem: vi.fn(),
  refreshDashboardCard: vi.fn(),
  removeDashboardWidget: vi.fn(),
  reorderDashboard: vi.fn(),
  saveDashboardDisplay: vi.fn(),
  showDashboardItem: vi.fn(),
  toggleGlobal: vi.fn(),
  togglePin: vi.fn(),
}));

const dashboardItem: DashboardItem = {
  id: 4,
  name: 'Cached export',
  description: null,
  source: 'report',
  query_definition: { report_template_id: 7, report_replay: { inputs: {}, outputMode: 'file', exportKind: 'csv' } },
  is_pinned: false,
  is_global: false,
  last_job_id: 'job-cache-42',
  created_at: '2026-10-23T12:00:00Z',
  updated_at: '2026-10-23T12:00:00Z',
  source_type: 'personal',
  position: 0,
  display_type: 'table',
  chart_config: null,
};

const cachedFileStatus: JobStatusResponse = {
  jobId: 'job-cache-42',
  status: 'completed',
  outputMode: 'file',
  downloadUrl: '/query/export/job-cache-42',
  sql: 'SELECT instance_uuid FROM instance',
  progressMessage: 'Completed',
  createdAt: null,
  startedAt: null,
  completedAt: null,
  rowCount: 241,
  executionTimeMs: 24,
};

function renderDashboardCard(item: DashboardItem, onUnpin = vi.fn()) {
  return render(
    <DashboardCard
      item={item}
      isAdmin={false}
      isDragging={false}
      isDragOver={false}
      onDragStart={() => undefined}
      onDragOver={() => undefined}
      onDrop={() => undefined}
      onDragEnd={() => undefined}
      onUnpin={onUnpin}
      onHide={() => undefined}
      onToggleGlobal={() => undefined}
      onExpand={() => undefined}
    />,
  );
}

describe('Dashboard cached file exports', () => {
  beforeEach(() => vi.mocked(checkJobStatus).mockResolvedValue(cachedFileStatus));
  afterEach(() => {
    cleanup();
    vi.clearAllMocks();
  });

  it('keeps a no-preview export available to the expanded results modal', async () => {
    const onExpand = vi.fn();
    render(
      <DashboardCard
        item={dashboardItem}
        isAdmin={false}
        isDragging={false}
        isDragOver={false}
        onDragStart={() => undefined}
        onDragOver={() => undefined}
        onDrop={() => undefined}
        onDragEnd={() => undefined}
        onUnpin={() => undefined}
        onHide={() => undefined}
        onToggleGlobal={() => undefined}
        onExpand={onExpand}
      />,
    );

    fireEvent.click(await screen.findByTitle('Expand results'));

    expect(onExpand).toHaveBeenCalledWith(
      expect.objectContaining({
        jobId: 'job-cache-42',
        outputMode: 'file',
        downloadUrl: '/query/export/job-cache-42',
        columns: [],
        rows: [],
      }),
      'Cached export',
    );
  });

  it('shows a retired refresh error while keeping the cached result available', async () => {
    vi.mocked(refreshDashboardCard).mockRejectedValue({
      response: { data: { error: 'This report has been retired.', fieldErrors: { campus: 'Choose a current campus.' } } },
    });
    const onExpand = vi.fn();
    render(
      <DashboardCard
        item={dashboardItem}
        isAdmin={false}
        isDragging={false}
        isDragOver={false}
        onDragStart={() => undefined}
        onDragOver={() => undefined}
        onDrop={() => undefined}
        onDragEnd={() => undefined}
        onUnpin={() => undefined}
        onHide={() => undefined}
        onToggleGlobal={() => undefined}
        onExpand={onExpand}
      />,
    );

    expect(await screen.findByTitle('Expand results')).toBeInTheDocument();
    fireEvent.click(screen.getByTitle('Re-run query'));

    expect(await screen.findByText('This report has been retired.')).toBeInTheDocument();
    expect(screen.getByText('campus: Choose a current campus.')).toBeInTheDocument();
    expect(screen.getByTitle('Expand results')).toBeInTheDocument();
    fireEvent.click(screen.getByTitle('Expand results'));
    expect(onExpand).toHaveBeenCalledWith(expect.objectContaining({ jobId: 'job-cache-42', outputMode: 'file' }), 'Cached export');
  });

  it('hides personal unpin without permission but keeps report-widget removal available', () => {
    const regularItem = { ...dashboardItem, source: 'builder' as const, canEdit: false };
    const { unmount } = renderDashboardCard(regularItem);
    expect(screen.queryByTitle('Remove from dashboard')).not.toBeInTheDocument();
    unmount();

    const onUnpin = vi.fn();
    renderDashboardCard({
      ...dashboardItem,
      canEdit: false,
      query_definition: { widget_template_id: 28 },
    }, onUnpin);
    fireEvent.click(screen.getByTitle('Remove from dashboard'));
    expect(onUnpin).toHaveBeenCalledOnce();
  });
});

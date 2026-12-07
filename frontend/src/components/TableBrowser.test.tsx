import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { TableDetail, TableSummary } from '../types';
import TableBrowser from './TableBrowser';

afterEach(() => cleanup());

describe('TableBrowser link status', () => {
  it('shows a selected table loading in Connected Tables until its details arrive', () => {
    const view = render(
      <TableBrowser
        tables={{} as Record<string, TableSummary>}
        selectedTables={['inventory.instance__t']}
        tableDetails={{}}
        tableLinkStatuses={{ 'inventory.instance__t': 'loading' }}
        onAddTable={vi.fn()}
        onRemoveTable={vi.fn()}
      />,
    );

    expect(screen.getByRole('status')).toHaveTextContent('Loading links… instance__t');

    view.rerender(
      <TableBrowser
        tables={{} as Record<string, TableSummary>}
        selectedTables={['inventory.instance__t']}
        tableDetails={{
          'inventory.instance__t': {
            relationships: { parents: [], children: [] },
          } as unknown as TableDetail,
        }}
        tableLinkStatuses={{ 'inventory.instance__t': 'loaded' }}
        onAddTable={vi.fn()}
        onRemoveTable={vi.fn()}
      />,
    );

    expect(screen.queryByRole('status')).not.toBeInTheDocument();
    expect(screen.queryByText('Connected Tables')).not.toBeInTheDocument();
  });
});

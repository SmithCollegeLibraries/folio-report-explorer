import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { CanonicalJoinEdge, TableDetail, TableSummary } from '../types';
import RelationshipPanel from './RelationshipPanel';

const selectedTables = ['inventory.instance__t', 'inventory.item__t'];
const tableDetails = {
  'inventory.instance__t': { relationships: { parents: [], children: [] } },
  'inventory.item__t': { relationships: { parents: [], children: [] } },
} as unknown as Record<string, TableDetail>;
const tables = {} as Record<string, TableSummary>;
const throughJoins = [
  { from_table: selectedTables[0], to_table: 'inventory.holdings_record__t' },
  { from_table: 'inventory.holdings_record__t', to_table: selectedTables[1] },
] as unknown as CanonicalJoinEdge[];

afterEach(() => cleanup());

describe('RelationshipPanel join discovery', () => {
  it('waits for details and discovery, names a through table, and warns when no path exists', () => {
    const view = render(
      <RelationshipPanel
        selectedTables={selectedTables}
        tableDetails={tableDetails}
        tables={tables}
        detailsLoading
      />,
    );
    expect(screen.queryByText('No direct relationships found')).not.toBeInTheDocument();

    view.rerender(
      <RelationshipPanel
        selectedTables={selectedTables}
        tableDetails={tableDetails}
        tables={tables}
        discoveryLoading
        defaultJoins={throughJoins}
      />,
    );
    expect(screen.queryByText('No direct relationships found')).not.toBeInTheDocument();
    expect(screen.queryByText(/connect through/)).not.toBeInTheDocument();

    view.rerender(
      <RelationshipPanel
        selectedTables={selectedTables}
        tableDetails={tableDetails}
        tables={tables}
        defaultJoins={throughJoins}
      />,
    );
    expect(screen.getByRole('status')).toHaveTextContent(
      'These tables connect through holdings_record__t.',
    );
    expect(screen.queryByText('No direct relationships found')).not.toBeInTheDocument();

    view.rerender(
      <RelationshipPanel
        selectedTables={selectedTables}
        tableDetails={tableDetails}
        tables={tables}
      />,
    );
    expect(screen.getByText('No direct relationships found')).toBeInTheDocument();
  });
});

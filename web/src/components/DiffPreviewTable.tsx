import { useMemo, useState } from 'react';
import type { ActionType, PreviewRow, ReasonCode } from '../types/sync';

interface DiffPreviewTableProps {
  rows: PreviewRow[];
  actionFilter: ActionType | 'all';
  onActionFilterChange: (action: ActionType | 'all') => void;
  truncated: boolean;
  maxPreviewRows: number;
  totalRows: number;
}

const ACTION_OPTIONS: Array<ActionType | 'all'> = [
  'all',
  'create',
  'update',
  'unchanged',
  'skip',
  'conflict',
];

const REASON_OPTIONS: Array<ReasonCode | 'all'> = [
  'all',
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'role_conflict_in_file',
  'stale_source',
  'duplicate_in_file',
];

const PAGE_SIZE = 50;

const ACTION_COLORS: Record<ActionType, { bg: string; fg: string }> = {
  create: { bg: '#dcfce7', fg: '#166534' },
  update: { bg: '#dbeafe', fg: '#1e40af' },
  unchanged: { bg: '#f1f5f9', fg: '#475569' },
  skip: { bg: '#fef3c7', fg: '#92400e' },
  conflict: { bg: '#fee2e2', fg: '#991b1b' },
};

export function DiffPreviewTable({
  rows,
  actionFilter,
  onActionFilterChange,
  truncated,
  maxPreviewRows,
  totalRows,
}: DiffPreviewTableProps) {
  const [reasonFilter, setReasonFilter] = useState<ReasonCode | 'all'>('all');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const filtered = useMemo(() => {
    const query = search.trim().toLowerCase();
    return rows.filter((row) => {
      if (actionFilter !== 'all' && row.action !== actionFilter) {
        return false;
      }
      if (reasonFilter !== 'all' && row.reason !== reasonFilter) {
        return false;
      }
      if (query !== '') {
        const haystack = `${row.email} ${row.first_name} ${row.last_name} ${row.course_code} ${row.detail}`.toLowerCase();
        if (!haystack.includes(query)) {
          return false;
        }
      }
      return true;
    });
  }, [rows, actionFilter, reasonFilter, search]);

  const totalPages = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const safePage = Math.min(page, totalPages);
  const pageRows = filtered.slice((safePage - 1) * PAGE_SIZE, safePage * PAGE_SIZE);

  return (
    <section>
      {truncated && (
        <p style={{ padding: '0.5rem 0.75rem', backgroundColor: '#fef3c7', borderRadius: 6, fontSize: '0.875rem' }}>
          Showing the first {maxPreviewRows.toLocaleString()} of {totalRows.toLocaleString()} rows in preview.
          Applying or downloading rejects.csv still processes the entire file.
        </p>
      )}

      <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.75rem', marginBottom: '0.75rem', alignItems: 'center' }}>
        <label style={{ fontSize: '0.875rem' }}>
          Action:{' '}
          <select
            value={actionFilter}
            onChange={(e) => {
              onActionFilterChange(e.target.value as ActionType | 'all');
              setPage(1);
            }}
          >
            {ACTION_OPTIONS.map((opt) => (
              <option key={opt} value={opt}>
                {opt}
              </option>
            ))}
          </select>
        </label>

        <label style={{ fontSize: '0.875rem' }}>
          Reason:{' '}
          <select
            value={reasonFilter}
            onChange={(e) => {
              setReasonFilter(e.target.value as ReasonCode | 'all');
              setPage(1);
            }}
          >
            {REASON_OPTIONS.map((opt) => (
              <option key={opt} value={opt}>
                {opt}
              </option>
            ))}
          </select>
        </label>

        <input
          type="search"
          placeholder="Search email, name, course..."
          value={search}
          onChange={(e) => {
            setSearch(e.target.value);
            setPage(1);
          }}
          style={{ padding: '0.35rem 0.5rem', minWidth: 220 }}
        />

        <span style={{ fontSize: '0.875rem', color: '#64748b', marginLeft: 'auto' }}>
          {filtered.length.toLocaleString()} matching rows
        </span>
      </div>

      <div style={{ overflowX: 'auto', border: '1px solid #e2e8f0', borderRadius: 8 }}>
        <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: '0.875rem' }}>
          <thead style={{ backgroundColor: '#f8fafc', textAlign: 'left' }}>
            <tr>
              <th style={{ padding: '0.5rem' }}>Line</th>
              <th style={{ padding: '0.5rem' }}>Action</th>
              <th style={{ padding: '0.5rem' }}>Reason</th>
              <th style={{ padding: '0.5rem' }}>Email</th>
              <th style={{ padding: '0.5rem' }}>Name</th>
              <th style={{ padding: '0.5rem' }}>Course</th>
              <th style={{ padding: '0.5rem' }}>Role</th>
              <th style={{ padding: '0.5rem' }}>Diff / Details</th>
            </tr>
          </thead>
          <tbody>
            {pageRows.map((row) => {
              const badge = ACTION_COLORS[row.action];
              const changeEntries = Object.entries(row.changes);
              return (
                <tr key={row.line} style={{ borderTop: '1px solid #e2e8f0' }}>
                  <td style={{ padding: '0.5rem' }}>{row.line}</td>
                  <td style={{ padding: '0.5rem' }}>
                    <span
                      style={{
                        backgroundColor: badge.bg,
                        color: badge.fg,
                        padding: '0.15rem 0.45rem',
                        borderRadius: 4,
                        fontWeight: 600,
                      }}
                    >
                      {row.action}
                    </span>
                  </td>
                  <td style={{ padding: '0.5rem', fontFamily: 'monospace' }}>{row.reason}</td>
                  <td style={{ padding: '0.5rem' }}>{row.email}</td>
                  <td style={{ padding: '0.5rem' }}>
                    {row.first_name} {row.last_name}
                  </td>
                  <td style={{ padding: '0.5rem' }}>{row.course_code}</td>
                  <td style={{ padding: '0.5rem' }}>{row.role}</td>
                  <td style={{ padding: '0.5rem' }}>
                    {changeEntries.length > 0 && (
                      <ul style={{ margin: 0, paddingLeft: '1rem' }}>
                        {changeEntries.map(([field, diff]) => (
                          <li key={field}>
                            <strong>{field}</strong>: {diff.old} &rarr; {diff.new}
                          </li>
                        ))}
                      </ul>
                    )}
                    {row.detail && <span style={{ color: '#64748b' }}>{row.detail}</span>}
                  </td>
                </tr>
              );
            })}
            {pageRows.length === 0 && (
              <tr>
                <td colSpan={8} style={{ padding: '1rem', textAlign: 'center', color: '#64748b' }}>
                  No rows match the selected filters.
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </div>

      {totalPages > 1 && (
        <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center', marginTop: '0.75rem' }}>
          <button type="button" disabled={safePage <= 1} onClick={() => setPage(safePage - 1)}>
            Previous
          </button>
          <span style={{ fontSize: '0.875rem' }}>
            Page {safePage} of {totalPages}
          </span>
          <button type="button" disabled={safePage >= totalPages} onClick={() => setPage(safePage + 1)}>
            Next
          </button>
        </div>
      )}
    </section>
  );
}

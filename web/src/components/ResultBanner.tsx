import { getRejectsDownloadUrl } from '../api/syncApi';
import type { ApplyResponse } from '../types/sync';

interface ResultBannerProps {
  result: ApplyResponse;
}

export function ResultBanner({ result }: ResultBannerProps) {
  const { summary } = result;
  const rejectedCount = summary.skipped + summary.conflicts;

  return (
    <section
      style={{
        padding: '1rem',
        borderRadius: 8,
        border: '1px solid #86efac',
        backgroundColor: '#f0fdf4',
        marginBottom: '1rem',
      }}
    >
      <h2 style={{ margin: '0 0 0.5rem', fontSize: '1.125rem', color: '#166534' }}>
        Import Applied ({result.elapsed_ms} ms)
      </h2>
      <p style={{ margin: '0 0 0.75rem', fontSize: '0.9rem', color: '#14532d' }}>
        Created: <strong>{summary.created}</strong> | Updated: <strong>{summary.updated}</strong> | Unchanged:{' '}
        <strong>{summary.unchanged}</strong> | Skipped: <strong>{summary.skipped}</strong> | Conflicts:{' '}
        <strong>{summary.conflicts}</strong>
      </p>

      {rejectedCount > 0 && (
        <a
          href={getRejectsDownloadUrl(result.import_token)}
          download="rejects.csv"
          style={{
            display: 'inline-block',
            padding: '0.45rem 0.9rem',
            borderRadius: 6,
            backgroundColor: '#b45309',
            color: '#fff',
            textDecoration: 'none',
            fontWeight: 600,
            fontSize: '0.875rem',
          }}
        >
          Download rejects.csv ({rejectedCount})
        </a>
      )}
    </section>
  );
}

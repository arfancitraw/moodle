import { useEffect, useState } from 'react';
import { checkHealth, type HealthStatus } from './api/client';
import { applyImport, getRejectsDownloadUrl, previewImport } from './api/syncApi';
import { DiffPreviewTable } from './components/DiffPreviewTable';
import { ResultBanner } from './components/ResultBanner';
import { SummaryBar } from './components/SummaryBar';
import { UploadPanel } from './components/UploadPanel';
import type { ActionType, ApplyResponse, PreviewResponse } from './types/sync';

type WorkflowState = 'idle' | 'uploading' | 'preview' | 'applying' | 'applied';

export function App() {
  const [health, setHealth] = useState<HealthStatus | null>(null);
  const [workflow, setWorkflow] = useState<WorkflowState>('idle');
  const [preview, setPreview] = useState<PreviewResponse | null>(null);
  const [applyResult, setApplyResult] = useState<ApplyResponse | null>(null);
  const [actionFilter, setActionFilter] = useState<ActionType | 'all'>('all');
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    checkHealth()
      .then(setHealth)
      .catch(() => {
        // Non-blocking status check on initial load.
      });
  }, []);

  const handleUpload = async (file: File) => {
    setWorkflow('uploading');
    setError(null);
    setApplyResult(null);
    setActionFilter('all');

    try {
      const response = await previewImport(file);
      setPreview(response);
      setWorkflow('preview');
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Preview failed');
      setWorkflow('idle');
    }
  };

  const handleApply = async () => {
    if (!preview) {
      return;
    }

    setWorkflow('applying');
    setError(null);

    try {
      const response = await applyImport(preview.import_token);
      setApplyResult(response);
      setWorkflow('applied');
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Apply failed');
      setWorkflow('preview');
    }
  };

  const handleReset = () => {
    setWorkflow('idle');
    setPreview(null);
    setApplyResult(null);
    setError(null);
    setActionFilter('all');
  };

  const hasChangesToApply =
    preview !== null && preview.summary.created + preview.summary.updated > 0;
  const rejectedCount =
    preview !== null ? preview.summary.skipped + preview.summary.conflicts : 0;

  return (
    <main
      style={{
        fontFamily: 'system-ui, -apple-system, sans-serif',
        maxWidth: 1120,
        margin: '1.5rem auto',
        padding: '0 1rem',
        color: '#0f172a',
      }}
    >
      <header style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'baseline', marginBottom: '1rem' }}>
        <div>
          <h1 style={{ margin: 0 }}>Enrolment Sync</h1>
          <p style={{ margin: '0.25rem 0 0', color: '#475569', fontSize: '0.9rem' }}>
            Upload &rarr; Parse &rarr; Validate &rarr; Diff Preview &rarr; Apply
          </p>
        </div>
        {health && (
          <span style={{ fontSize: '0.8rem', color: '#15803d', fontWeight: 600 }}>
            API: {health.status} ({health.timezone})
          </span>
        )}
      </header>

      <UploadPanel
        disabled={workflow === 'uploading' || workflow === 'applying'}
        onUpload={handleUpload}
      />

      {error && (
        <div
          role="alert"
          style={{
            padding: '0.75rem 1rem',
            borderRadius: 6,
            backgroundColor: '#fef2f2',
            border: '1px solid #fecaca',
            color: '#991b1b',
            marginBottom: '1rem',
          }}
        >
          {error}
        </div>
      )}

      {applyResult && <ResultBanner result={applyResult} />}

      {preview && (
        <>
          <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.75rem', alignItems: 'center', marginBottom: '1rem' }}>
            <span style={{ fontSize: '0.9rem', color: '#334155' }}>
              File: <strong>{preview.filename}</strong> ({preview.elapsed_ms} ms)
            </span>

            <button
              type="button"
              disabled={workflow !== 'preview' || !hasChangesToApply}
              onClick={handleApply}
              style={{
                padding: '0.5rem 1rem',
                borderRadius: 6,
                border: 'none',
                backgroundColor: workflow !== 'preview' || !hasChangesToApply ? '#94a3b8' : '#15803d',
                color: '#fff',
                cursor: workflow !== 'preview' || !hasChangesToApply ? 'not-allowed' : 'pointer',
                fontWeight: 600,
              }}
            >
              {workflow === 'applying'
                ? 'Applying...'
                : workflow === 'applied'
                  ? 'Applied'
                  : 'Apply Import'}
            </button>

            {rejectedCount > 0 && workflow !== 'applied' && (
              <a
                href={getRejectsDownloadUrl(preview.import_token)}
                download="rejects.csv"
                style={{
                  padding: '0.45rem 0.9rem',
                  borderRadius: 6,
                  border: '1px solid #b45309',
                  color: '#b45309',
                  textDecoration: 'none',
                  fontWeight: 600,
                  fontSize: '0.875rem',
                }}
              >
                Download rejects.csv ({rejectedCount})
              </a>
            )}

            <button type="button" onClick={handleReset} style={{ marginLeft: 'auto' }}>
              Reset
            </button>
          </div>

          <SummaryBar
            summary={preview.summary}
            activeAction={actionFilter}
            onSelectAction={setActionFilter}
          />

          <DiffPreviewTable
            rows={preview.rows}
            actionFilter={actionFilter}
            onActionFilterChange={setActionFilter}
            truncated={preview.truncated}
            maxPreviewRows={preview.max_preview_rows}
            totalRows={preview.summary.total_rows}
          />
        </>
      )}
    </main>
  );
}

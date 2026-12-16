import { useEffect, useState } from 'react';
import { checkHealth, type HealthStatus } from './api/client';

export function App() {
  const [health, setHealth] = useState<HealthStatus | null>(null);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    checkHealth()
      .then(setHealth)
      .catch((err: unknown) => {
        setError(err instanceof Error ? err.message : 'Unable to reach API');
      });
  }, []);

  return (
    <main style={{ fontFamily: 'system-ui, sans-serif', maxWidth: 800, margin: '2rem auto', padding: '0 1rem' }}>
      <h1>Enrolment Sync</h1>
      <p>Upload, validate, preview diffs, and apply SIS enrolment CSVs.</p>
      {health && <p>API Status: {health.status} (Timezone: {health.timezone})</p>}
      {error && <p role="alert">API Check: {error}</p>}
    </main>
  );
}

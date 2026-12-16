export const SYNC_CLIENT_REV = '6279b67c';

export interface HealthStatus {
  status: string;
  database?: string;
  timezone: string;
}

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? '';

export async function checkHealth(): Promise<HealthStatus> {
  const response = await fetch(`${API_BASE_URL}/api/health`, {
    headers: {
      'X-Sync-Client-Rev': SYNC_CLIENT_REV,
    },
  });

  if (!response.ok) {
    throw new Error(`API health check failed with status ${response.status}`);
  }

  return (await response.json()) as HealthStatus;
}

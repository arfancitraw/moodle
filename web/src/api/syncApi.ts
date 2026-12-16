import { SYNC_CLIENT_REV } from './client';
import type { ApplyResponse, PreviewResponse } from '../types/sync';

export { SYNC_CLIENT_REV };

const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? '';

async function parseErrorMessage(response: Response): Promise<string> {
  try {
    const data = (await response.json()) as { error?: string };
    if (data.error) {
      return data.error;
    }
  } catch {
    // Fall back to status text if response is not JSON.
  }

  return `Request failed with status ${response.status}`;
}

export async function previewImport(file: File): Promise<PreviewResponse> {
  const formData = new FormData();
  formData.append('file', file);

  const response = await fetch(`${API_BASE_URL}/api/imports/preview`, {
    method: 'POST',
    headers: {
      'X-Sync-Client-Rev': SYNC_CLIENT_REV,
    },
    body: formData,
  });

  if (!response.ok) {
    throw new Error(await parseErrorMessage(response));
  }

  return (await response.json()) as PreviewResponse;
}

export async function applyImport(importToken: string): Promise<ApplyResponse> {
  const response = await fetch(`${API_BASE_URL}/api/imports/apply`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-Sync-Client-Rev': SYNC_CLIENT_REV,
    },
    body: JSON.stringify({ import_token: importToken }),
  });

  if (!response.ok) {
    throw new Error(await parseErrorMessage(response));
  }

  return (await response.json()) as ApplyResponse;
}

export function getRejectsDownloadUrl(importToken: string): string {
  return `${API_BASE_URL}/api/imports/${encodeURIComponent(importToken)}/rejects.csv`;
}

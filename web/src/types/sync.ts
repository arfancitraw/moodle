export type ActionType = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export type ReasonCode =
  | 'ok'
  | 'invalid_email'
  | 'missing_field'
  | 'bad_date'
  | 'ends_before_start'
  | 'role_conflict_in_file'
  | 'stale_source'
  | 'duplicate_in_file';

export interface FieldChange {
  old: string;
  new: string;
}

export interface PreviewRow {
  line: number;
  action: ActionType;
  reason: ReasonCode;
  detail: string;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  status: string;
  changes: Record<string, FieldChange>;
}

export interface ImportSummary {
  total_rows: number;
  created: number;
  updated: number;
  unchanged: number;
  skipped: number;
  conflicts: number;
}

export interface PreviewResponse {
  import_token: string;
  filename: string;
  summary: ImportSummary;
  elapsed_ms: number;
  truncated: boolean;
  max_preview_rows: number;
  rows: PreviewRow[];
}

export interface ApplyResponse {
  import_token: string;
  applied: boolean;
  elapsed_ms: number;
  summary: ImportSummary;
}

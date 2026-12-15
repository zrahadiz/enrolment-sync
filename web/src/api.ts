export const SYNC_CLIENT_REV = '6279b67c';

export type ImportAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';
export type ActionFilter = ImportAction | 'all';
export type PreviewGroup = 'accepted' | 'rejected';

export interface ImportSummary {
  id: number;
  filename: string;
  status: string;
  base_revision: number | null;
  created_at: string;
  applied_at: string | null;
  total: number;
  counts: Record<ImportAction, number>;
  snapshot_preview: { status: 'allowed' | 'withheld' | 'empty'; total: number } | null;
}

export interface RemovalPage {
  status: 'allowed' | 'withheld' | 'empty' | 'unavailable';
  page: number;
  limit: number;
  total: number;
  rows: Array<{
    enrolment_id: number | string; email: string; first_name: string; last_name: string;
    course_code: string; role: string; status: string;
  }>;
}

export function getRemovals(id: number, page: number, signal: AbortSignal): Promise<RemovalPage> {
  return request<RemovalPage>(`/api/imports/${id}/removals?page=${page}&limit=10`, { signal });
}

export interface ValidationError {
  field: string;
  reason: string;
  message: string;
}

export interface PreviewRow {
  line: number;
  action: ImportAction;
  reason: string;
  email: string | null;
  first_name: string | null;
  last_name: string | null;
  course_code: string | null;
  role: string | null;
  status: string | null;
  starts_at: string | null;
  ends_at: string | null;
  source_updated_at: string | null;
  validation_errors: ValidationError[];
  change_details: Record<string, unknown>;
  raw_fields?: Partial<Record<'email' | 'first_name' | 'last_name' | 'course_code' | 'role', string | null>>;
}

export interface PreviewPage {
  id: number;
  page: number;
  limit: number;
  total: number;
  rows: PreviewRow[];
}

export interface ApplyResult {
  status: string;
  revision: number;
  domain_changed: boolean;
  already_applied: boolean;
  removed: number;
}

export class ApiError extends Error {
  constructor(message: string, readonly status: number, readonly resultStatus?: string) {
    super(message);
    this.name = 'ApiError';
  }
}

async function request<T>(url: string, options: RequestInit = {}): Promise<T> {
  let response: Response;
  try {
    response = await fetch(url, options);
  } catch (error: unknown) {
    if (error instanceof Error && error.name === 'AbortError') throw error;
    throw new ApiError('Could not reach the API. Check that the services are running.', 0);
  }

  let body: unknown;
  try {
    body = await response.json();
  } catch {
    throw new ApiError('The API returned an unexpected response.', response.status);
  }
  if (!response.ok) {
    const message = typeof body === 'object' && body !== null && 'error' in body &&
      typeof body.error === 'string' ? body.error : 'The request could not be completed.';
    const resultStatus = typeof body === 'object' && body !== null && 'status' in body &&
      typeof body.status === 'string' ? body.status : undefined;
    throw new ApiError(message, response.status, resultStatus);
  }
  return body as T;
}

export function applyPreview(id: number, confirmEmptySnapshot = false): Promise<ApplyResult> {
  return request<ApplyResult>(`/api/imports/${id}/apply`, {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(confirmEmptySnapshot ? { confirm_empty_snapshot: true } : {}),
  });
}

export async function createPreview(file: File): Promise<number> {
  const form = new FormData();
  form.append('file', file);
  const result = await request<{ id: number }>('/api/imports/preview', { method: 'POST', body: form });
  if (!Number.isSafeInteger(result.id) || result.id < 1) {
    throw new ApiError('The API returned an invalid preview ID.', 0);
  }
  return result.id;
}

export function getSummary(id: number): Promise<ImportSummary> {
  return request<ImportSummary>(`/api/imports/${id}`);
}

export function getRows(
  id: number, page: number, action: ActionFilter, signal: AbortSignal, group: PreviewGroup,
): Promise<PreviewPage> {
  const query = new URLSearchParams({ page: String(page), limit: '10', group });
  if (action !== 'all') query.set('action', action);
  return request<PreviewPage>(`/api/imports/${id}/rows?${query}`, { signal });
}

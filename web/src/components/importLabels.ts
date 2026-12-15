import type { ImportAction } from '../api';

export const actions: { key: ImportAction; label: string; description: string }[] = [
  { key: 'create', label: 'Create', description: 'New enrolments' },
  { key: 'update', label: 'Update', description: 'Changes found' },
  { key: 'unchanged', label: 'Unchanged', description: 'Already up to date' },
  { key: 'skip', label: 'Skipped', description: 'Needs attention' },
  { key: 'conflict', label: 'Conflicts', description: 'Needs review' },
];

export const reasons: Record<string, string> = {
  ok: 'Ready to sync',
  invalid_email: 'Invalid email address',
  missing_field: 'Missing or invalid field',
  bad_date: 'Invalid or ambiguous date',
  ends_before_start: 'End date is before start',
  role_conflict_in_file: 'Conflicting roles in file',
  stale_source: 'Source data needs review',
  duplicate_in_file: 'Duplicate in file',
};


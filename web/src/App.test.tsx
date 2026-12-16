import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import App from './App';
import { RemovalPreview } from './components/RemovalPreview';

const summary = {
  id: 42,
  filename: 'students.csv',
  status: 'previewed',
  base_revision: 0,
  created_at: '2026-01-01T00:00:00Z',
  applied_at: null,
  total: 12,
  counts: { create: 10, update: 0, unchanged: 0, skip: 2, conflict: 0 },
  snapshot_preview: null,
};

const row = {
  line: 1,
  action: 'create',
  reason: 'ok',
  email: 'student@example.com',
  first_name: 'Alex',
  last_name: 'Smith',
  course_code: 'COURSE-1',
  role: 'student',
  status: 'active',
  starts_at: '2026-01-01T00:00:00Z',
  ends_at: '2026-12-01T00:00:00Z',
  source_updated_at: '2025-12-01T00:00:00Z',
  validation_errors: [],
  change_details: { enrolment: { before: null, after: { role: 'student', status: 'active' } } },
};

const removalRows = [1, 2].map((id) => ({
  enrolment_id: id, email: `person${id}@example.test`, first_name: 'Example', last_name: 'Person',
  course_code: `COURSE-${id}`, role: 'student', status: 'active',
}));

function response(value: unknown, status = 200): Response {
  return new Response(JSON.stringify(value), { status, headers: { 'Content-Type': 'application/json' } });
}

describe('import preview', () => {
  afterEach(() => vi.unstubAllGlobals());

  it('shows withheld missing enrolments without implying they will be removed', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({ status: 'withheld', page: 1, limit: 10, total: 1,
      rows: [{ enrolment_id: 1, email: 'example@example.test', first_name: 'Example', last_name: 'Person',
        course_code: 'COURSE-1', role: 'student', status: 'active' }] })));
    render(<RemovalPreview summary={{ ...summary, snapshot_preview: { status: 'withheld', total: 1 } }} />);
    expect(screen.getByText(/removals are withheld/i)).toBeInTheDocument();
    expect(await screen.findByText('example@example.test')).toBeInTheDocument();
  });

  it('pages through missing enrolments', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const page = Number(new URL(String(input), 'http://localhost').searchParams.get('page'));
      return response({ status: 'allowed', page, limit: 10, total: 11,
        rows: [{ enrolment_id: page, email: `person${page}@example.test`, first_name: 'Example', last_name: 'Person',
          course_code: 'COURSE-1', role: 'student', status: 'active' }] });
    }));
    const user = userEvent.setup();
    render(<RemovalPreview summary={{ ...summary, snapshot_preview: { status: 'allowed', total: 11 } }} />);
    expect(await screen.findByText('person1@example.test')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Next unmatched enrolments page' }));
    expect(await screen.findByText('person2@example.test')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Next unmatched enrolments page' })).toBeDisabled();
  });

  it('blocks applying removals until the removal preview loads successfully', async () => {
    let removalRequests = 0;
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.pathname.endsWith('/removals')) {
        removalRequests++;
        return removalRequests === 1 ? response({ error: 'Could not load removals.' }, 500)
          : response({ status: 'allowed', page: 1, limit: 10, total: 2, rows: removalRows });
      }
      if (url.pathname.endsWith('/rows')) return response({ id: 42, page: 1, limit: 10, total: 0, rows: [] });
      return response({ ...summary, snapshot_preview: { status: 'allowed', total: 2 } });
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load removals.');
    expect(screen.getByRole('button', { name: 'Apply import' })).toBeDisabled();
    await user.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('person1@example.test')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Apply import' })).toBeEnabled();
  });

  it('shows conflicting rows in the review without requesting a choice', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.pathname.endsWith('/rows')) {
        const rejected = url.searchParams.get('group') === 'rejected';
        return response({ id: 42, page: 1, limit: 10, total: rejected ? 2 : 0,
          rows: rejected ? [
            { ...row, line: 1, action: 'conflict', reason: 'role_conflict_in_file' },
            { ...row, line: 2, role: 'teacher', action: 'conflict', reason: 'role_conflict_in_file' },
          ] : [] });
      }
      return response({ ...summary, counts: { ...summary.counts, conflict: 2 } });
    });
    vi.stubGlobal('fetch', fetchMock);
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    expect(await screen.findByRole('heading', { name: /review your import/i })).toBeInTheDocument();
    const rejected = await screen.findByRole('table', { name: 'Rejected records' });
    expect(within(rejected).getAllByText('Conflicts')).toHaveLength(2);
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Apply import' })).toBeEnabled();
    expect(fetchMock.mock.calls.every(([input]) => !String(input).includes('/conflicts'))).toBe(true);
  });

  it('accepts a dropped file and sends it for preview', async () => {
    const file = new File(['csv'], 'dropped.csv', { type: 'text/csv' });
    const fetchMock = vi.fn(async (_input: RequestInfo | URL, init?: RequestInit) => {
      const uploaded = (init?.body as FormData).get('file');
      expect(uploaded).toBeInstanceOf(File);
      expect((uploaded as File).name).toBe('dropped.csv');
      return response({ error: 'Test response.' }, 422);
    });
    vi.stubGlobal('fetch', fetchMock);
    const user = userEvent.setup();
    render(<App />);
    const dropzone = screen.getByText('Choose a CSV file or drag it here').closest('label');
    if (!dropzone) throw new Error('Upload dropzone was not found.');

    fireEvent.dragOver(dropzone);
    expect(dropzone).toHaveClass('dragging');
    fireEvent.drop(dropzone, { dataTransfer: { files: { item: () => file } } });
    expect(dropzone).not.toHaveClass('dragging');
    expect(screen.getByText('dropped.csv')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Test response.');
    expect(fetchMock).toHaveBeenCalledOnce();
  });

  it('rejects an oversized dropped file before preview', () => {
    const file = new File(['csv'], 'large.csv', { type: 'text/csv' });
    Object.defineProperty(file, 'size', { value: 100 * 1024 * 1024 + 1 });
    render(<App />);
    const dropzone = screen.getByText('Choose a CSV file or drag it here').closest('label');
    if (!dropzone) throw new Error('Upload dropzone was not found.');

    fireEvent.drop(dropzone, { dataTransfer: { files: { item: () => file } } });
    expect(screen.getByRole('alert')).toHaveTextContent('The file must be 100 MiB or smaller.');
    expect(screen.getByRole('button', { name: 'Preview import' })).toBeDisabled();
  });

  it('uploads a file, displays the preview, filters and pages through results', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname === '/api/imports/preview') {
        expect(init?.method).toBe('POST');
        expect(init?.body).toBeInstanceOf(FormData);
        return response({ id: 42, status: 'previewed' }, 201);
      }
      if (url.pathname === '/api/imports/42') return response(summary);
      const filter = url.searchParams.get('action');
      const page = Number(url.searchParams.get('page'));
      if (url.searchParams.get('group') === 'rejected') {
        return response({
          id: 42, page, limit: 10, total: 2,
          rows: [{ ...row, line: 5, action: 'skip', reason: 'invalid_email', email: null,
            first_name: null, last_name: null, course_code: null, role: null,
            raw_fields: { email: 'invalid-email', first_name: 'Alex', last_name: 'Smith', course_code: 'COURSE-1', role: 'student' },
            validation_errors: [{ field: 'email', reason: 'invalid_email', message: 'Email address is invalid.' }],
            change_details: {} }],
        });
      }
      expect(filter).toBeNull();
      return response({ id: 42, page, limit: 10, total: 12, rows: [{ ...row, line: page === 1 ? 1 : 11 }] });
    });
    vi.stubGlobal('fetch', fetchMock);
    const user = userEvent.setup();
    render(<App />);

    const button = screen.getByRole('button', { name: /preview import/i });
    expect(button).toBeDisabled();
    await user.upload(screen.getByLabelText(/choose a csv file or drag it here/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    expect(button).toBeEnabled();
    await user.click(button);
    expect(await screen.findByRole('heading', { name: /review your import/i })).toBeInTheDocument();
    expect(await screen.findByText('student@example.com')).toBeInTheDocument();
    const accepted = screen.getByRole('region', { name: 'Accepted records' });
    const rejected = screen.getByRole('region', { name: 'Rejected records' });
    expect(await within(rejected).findByText('invalid-email')).toBeInTheDocument();
    await user.click(within(accepted).getByText('View details'));
    expect(within(accepted).getByText('Enrolment')).toBeInTheDocument();

    await user.click(within(accepted).getByRole('button', { name: 'Next accepted page' }));
    await waitFor(() => expect(within(accepted).getByText('Page 2 of 2')).toBeInTheDocument());
    expect(within(rejected).getByText('Page 1 of 1')).toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([input]) => String(input).includes('page=2') && String(input).includes('group=accepted'))).toBe(true);

    await user.selectOptions(within(rejected).getByLabelText('Show'), 'skip');
    expect(await within(rejected).findByText('Invalid email address')).toBeInTheDocument();
    const table = within(rejected).getByRole('table');
    await user.click(within(table).getByText('View details'));
    expect(within(table).getByText(/Email address is invalid/)).toBeInTheDocument();
    expect(fetchMock.mock.calls.some(([input]) => String(input).includes('action=skip'))).toBe(true);
  });

  it('shows an API error without entering the preview', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => response({ error: 'CSV header is missing required columns.' }, 422)));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file or drag it here/i), new File(['bad'], 'bad.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: /preview import/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent('CSV header is missing required columns.');
    expect(screen.queryByRole('heading', { name: /review your import/i })).not.toBeInTheDocument();
  });

  it('retries loading preview rows after a temporary API error', async () => {
    let rowRequests = 0;
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.includes('/rows?')) {
        if (url.includes('group=rejected')) return response({ id: 42, page: 1, limit: 10, total: 0, rows: [] });
        rowRequests++;
        return rowRequests === 1
          ? response({ error: 'Could not load rows.' }, 500)
          : response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
      }
      return response(summary);
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load rows.');
    await user.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('student@example.com')).toBeInTheDocument();
    expect(rowRequests).toBe(2);
  });

  it('cancels an in-flight row request when the filter changes', async () => {
    const signals: AbortSignal[] = [];
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.pathname.endsWith('/rows')) {
        if (url.searchParams.get('group') === 'accepted') {
          return response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
        }
        if (!url.searchParams.has('action')) {
          const signal = init?.signal;
          if (!signal) throw new Error('Expected an abort signal.');
          signals.push(signal);
          return new Promise<Response>((_resolve, reject) => {
            signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
          });
        }
        return response({
          id: 42, page: 1, limit: 10, total: 1,
          rows: [{ ...row, line: 5, action: 'skip', reason: 'invalid_email', email: null }],
        });
      }
      return response(summary);
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await waitFor(() => expect(signals).toHaveLength(1));
    await user.selectOptions(within(screen.getByRole('region', { name: 'Rejected records' })).getByLabelText('Show'), 'skip');
    expect(await screen.findByText('Invalid email address')).toBeInTheDocument();
    expect(signals[0].aborted).toBe(true);
    expect(screen.queryByRole('alert')).not.toBeInTheDocument();
  });

  it('confirms before applying and keeps the result while filtering', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.pathname.endsWith('/apply')) {
        expect(init?.method).toBe('POST');
        expect(init?.headers).toEqual({ 'Content-Type': 'application/json' });
        return response({ status: 'applied', revision: 1, domain_changed: true, already_applied: false });
      }
      if (url.pathname.endsWith('/rows')) return response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
      return response(summary);
    });
    vi.stubGlobal('fetch', fetchMock);
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    expect(screen.getByRole('link', { name: 'Download rejects.csv' })).toHaveAttribute('href', '/api/imports/42/rejects.csv');
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    expect(fetchMock.mock.calls.some(([input]) => String(input).endsWith('/apply'))).toBe(false);
    await user.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('button', { name: 'Confirm apply' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByRole('heading', { name: 'Import complete' })).toBeInTheDocument();
    expect(screen.getByText(/Eligible changes have been applied/)).toBeInTheDocument();
    await user.selectOptions(within(screen.getByRole('region', { name: 'Rejected records' })).getByLabelText('Show'), 'skip');
    expect(screen.getByRole('heading', { name: 'Import complete' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Apply import' })).not.toBeInTheDocument();
  });

  it('requires a separate acknowledgement before applying a header-only snapshot', async () => {
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.pathname.endsWith('/apply')) {
        expect(JSON.parse(String(init?.body))).toEqual({ confirm_empty_snapshot: true });
        return response({ status: 'applied', revision: 1, domain_changed: true, already_applied: false, removed: 2 });
      }
      if (url.pathname.endsWith('/removals')) return response({ status: 'empty', page: 1, limit: 10, total: 2, rows: removalRows });
      if (url.pathname.endsWith('/rows')) return response({ id: 42, page: 1, limit: 10, total: 0, rows: [] });
      return response({ ...summary, total: 0, snapshot_preview: { status: 'empty', total: 2 } });
    });
    vi.stubGlobal('fetch', fetchMock);
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'empty.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Apply import' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    expect(screen.getByRole('button', { name: 'Confirm apply' })).toBeDisabled();
    await user.click(screen.getByRole('checkbox', { name: /remove all 2 existing enrolments/i }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByText(/2 enrolments removed/i)).toBeInTheDocument();
  });

  it('requires a new empty-file acknowledgement after replacing an outdated preview', async () => {
    let previewId = 41;
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: ++previewId }, 201);
      if (url.pathname.endsWith('/apply')) return response({ status: 'outdated', error: 'Preview is outdated.' }, 409);
      if (url.pathname.endsWith('/removals')) return response({ status: 'empty', page: 1, limit: 10, total: 2, rows: removalRows });
      if (url.pathname.endsWith('/rows')) return response({ id: previewId, page: 1, limit: 10, total: 0, rows: [] });
      return response({ ...summary, id: previewId, total: 0, snapshot_preview: { status: 'empty', total: 2 } });
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'empty.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Apply import' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    await user.click(screen.getByRole('checkbox', { name: /remove all 2 existing enrolments/i }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    await user.click(await screen.findByRole('button', { name: 'Create fresh preview' }));
    await waitFor(() => expect(screen.getByRole('link', { name: 'Download rejects.csv' })).toHaveAttribute('href', '/api/imports/43/rejects.csv'));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Apply import' })).toBeEnabled());
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    expect(screen.getByRole('button', { name: 'Confirm apply' })).toBeDisabled();
    expect(screen.getByRole('checkbox', { name: /remove all 2 existing enrolments/i })).not.toBeChecked();
  });

  it('recovers from an outdated preview by making a fresh preview', async () => {
    let previewCount = 0;
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = new URL(String(input), 'http://localhost');
      if (url.pathname.endsWith('/preview')) return response({ id: ++previewCount === 1 ? 42 : 43 }, 201);
      if (url.pathname.endsWith('/apply')) return response({ status: 'outdated', error: 'Preview is outdated.' }, 409);
      if (url.pathname.endsWith('/rows')) return response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
      return response({ ...summary, id: Number(url.pathname.split('/').pop()) });
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('No changes from this preview were applied');
    await user.selectOptions(within(screen.getByRole('region', { name: 'Rejected records' })).getByLabelText('Show'), 'skip');
    expect(screen.getByRole('alert')).toHaveTextContent('outdated');
    await user.click(screen.getByRole('button', { name: 'Create fresh preview' }));
    await waitFor(() => expect(screen.getByRole('link', { name: 'Download rejects.csv' })).toHaveAttribute('href', '/api/imports/43/rejects.csv'));
    expect(screen.getByRole('button', { name: 'Apply import' })).toBeInTheDocument();
  });

  it('shows an already-applied response without claiming additional changes', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.endsWith('/apply')) return response({ status: 'applied', revision: 1, domain_changed: false, already_applied: true });
      if (url.includes('/rows?')) return response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
      return response(summary);
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByText('This preview was already applied')).toBeInTheDocument();
    expect(screen.getByText(/No additional changes were made/)).toBeInTheDocument();
  });

  it('can retry an apply after a connection failure and show an already-applied result', async () => {
    let applyRequests = 0;
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.endsWith('/apply')) {
        applyRequests++;
        if (applyRequests === 1) throw new TypeError('Connection lost');
        return response({ status: 'applied', revision: 1, domain_changed: false, already_applied: true });
      }
      if (url.includes('/rows?')) return response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
      return response(summary);
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not reach the API');
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByText('This preview was already applied')).toBeInTheDocument();
    expect(screen.getByText(/No additional changes were made/)).toBeInTheDocument();
    expect(applyRequests).toBe(2);
  });

  it('does not mistake other 409 errors for an outdated preview', async () => {
    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input);
      if (url.endsWith('/preview')) return response({ id: 42 }, 201);
      if (url.endsWith('/apply')) return response({ error: 'Import does not have an applicable preview.' }, 409);
      if (url.includes('/rows?')) return response({ id: 42, page: 1, limit: 10, total: 1, rows: [row] });
      return response(summary);
    }));
    const user = userEvent.setup();
    render(<App />);
    await user.upload(screen.getByLabelText(/choose a csv file/i), new File(['csv'], 'students.csv', { type: 'text/csv' }));
    await user.click(screen.getByRole('button', { name: 'Preview import' }));
    await screen.findByRole('heading', { name: 'Review your import' });
    await user.click(screen.getByRole('button', { name: 'Apply import' }));
    await user.click(screen.getByRole('button', { name: 'Confirm apply' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Import does not have an applicable preview.');
    expect(screen.queryByRole('button', { name: 'Create fresh preview' })).not.toBeInTheDocument();
  });
});

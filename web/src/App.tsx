import { useEffect, useRef, useState } from 'react';
import type { ChangeEvent, DragEvent, FormEvent, ReactNode } from 'react';
import { ApiError, applyPreview, createPreview, getRows, getSummary } from './api';
import type { ActionFilter, ApplyResult, ImportAction, ImportSummary, PreviewPage, PreviewRow } from './api';

const actions: { key: ImportAction; label: string; description: string }[] = [
  { key: 'create', label: 'Create', description: 'New enrolments' },
  { key: 'update', label: 'Update', description: 'Changes found' },
  { key: 'unchanged', label: 'Unchanged', description: 'Already up to date' },
  { key: 'skip', label: 'Skipped', description: 'Needs attention' },
  { key: 'conflict', label: 'Conflicts', description: 'Needs review' },
];

const reasons: Record<string, string> = {
  ok: 'Ready to sync',
  invalid_email: 'Invalid email address',
  missing_field: 'Missing or invalid field',
  bad_date: 'Invalid or ambiguous date',
  ends_before_start: 'End date is before start',
  role_conflict_in_file: 'Conflicting roles in file',
  stale_source: 'Source data needs review',
  duplicate_in_file: 'Duplicate in file',
};

function Icon({ children, className = '' }: { children: ReactNode; className?: string }) {
  return (
    <svg className={className} width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
      strokeWidth="1.7" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      {children}
    </svg>
  );
}

function UploadIcon() {
  return <Icon><path d="M12 16V4m-4 4 4-4 4 4" /><path d="M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" /></Icon>;
}

function FileIcon() {
  return <Icon><path d="M7 3h7l4 4v14H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" /><path d="M14 3v5h4M8 13h7M8 17h7" /></Icon>;
}

function ArrowIcon() {
  return <Icon><path d="M4 12h15m-5-5 5 5-5 5" /></Icon>;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? value as Record<string, unknown> : null;
}

function displayValue(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') return String(value);
  return JSON.stringify(value);
}

function Changes({ label, value }: { label: string; value: unknown }) {
  const change = asRecord(value);
  const after = asRecord(change?.after);
  const before = asRecord(change?.before);
  if (!change || !after) return null;
  const fields = Object.keys(after).filter((key) => !before || before[key] !== after[key]);
  if (fields.length === 0) return <p className="detail-hint">No {label.toLowerCase()} field changes.</p>;

  return (
    <div className="change-group">
      <h4>{label}</h4>
      {label === 'Person' && <p className="detail-hint">Person details are shared across enrolments.</p>}
      <dl className="change-list">
        {fields.map((field) => (
          <div key={field}>
            <dt>{field.replaceAll('_', ' ')}</dt>
            <dd><span>{displayValue(before?.[field])}</span><span className="change-arrow">→</span><strong>{displayValue(after[field])}</strong></dd>
          </div>
        ))}
      </dl>
    </div>
  );
}

function RowDetails({ row }: { row: PreviewRow }) {
  const details = row.change_details;
  const hasDetails = row.validation_errors.length > 0 || Object.keys(details).length > 0;
  if (!hasDetails) return <span className="muted">—</span>;

  return (
    <details className="row-details">
      <summary>View details</summary>
      <div className="details-panel">
        {row.validation_errors.length > 0 && (
          <div className="change-group">
            <h4>Validation</h4>
            <ul>{row.validation_errors.map((error, index) => <li key={`${error.field}-${index}`}><strong>{error.field.replaceAll('_', ' ')}:</strong> {error.message}</li>)}</ul>
          </div>
        )}
        {typeof details.explanation === 'string' && <p className="detail-hint">{details.explanation}</p>}
        <Changes label="Enrolment" value={details.enrolment} />
        <Changes label="Person" value={details.person} />
        {details.person !== undefined && asRecord(details.person)?.owner_line !== row.line && (
          <p className="detail-hint">This person change is attributed to record {displayValue(asRecord(details.person)?.owner_line)}.</p>
        )}
      </div>
    </details>
  );
}

function App() {
  const [file, setFile] = useState<File | null>(null);
  const [dragging, setDragging] = useState(false);
  const [uploading, setUploading] = useState(false);
  const [uploadError, setUploadError] = useState('');
  const [summary, setSummary] = useState<ImportSummary | null>(null);
  const [filter, setFilter] = useState<ActionFilter>('all');
  const [page, setPage] = useState(1);
  const [pageData, setPageData] = useState<PreviewPage | null>(null);
  const [rowsLoading, setRowsLoading] = useState(false);
  const [rowsError, setRowsError] = useState('');
  const [retryKey, setRetryKey] = useState(0);
  const [confirming, setConfirming] = useState(false);
  const [applying, setApplying] = useState(false);
  const [applyError, setApplyError] = useState('');
  const [outdated, setOutdated] = useState(false);
  const [applyResult, setApplyResult] = useState<ApplyResult | null>(null);
  const inputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (!summary) return;
    const controller = new AbortController();
    getRows(summary.id, page, filter, controller.signal)
      .then((result) => {
        setPageData(result);
        setRowsError('');
      })
      .catch((error: unknown) => {
        if (controller.signal.aborted) return;
        setPageData(null);
        setRowsError(error instanceof Error ? error.message : 'Could not load preview rows.');
      })
      .finally(() => {
        if (!controller.signal.aborted) setRowsLoading(false);
      });
    return () => controller.abort();
  }, [summary, page, filter, retryKey]);

  function chooseFile(next: File | null) {
    setUploadError('');
    if (next && next.size > 100 * 1024 * 1024) {
      setFile(null);
      setUploadError('The file must be 100 MiB or smaller.');
      return;
    }
    setFile(next);
  }

  function onDrop(event: DragEvent<HTMLLabelElement>) {
    event.preventDefault();
    setDragging(false);
    if (!uploading) chooseFile(event.dataTransfer.files.item(0));
  }

  function onFileChange(event: ChangeEvent<HTMLInputElement>) {
    const selected = event.target.files?.item(0) ?? null;
    event.target.value = '';
    chooseFile(selected);
  }

  async function buildPreview() {
    if (!file || uploading) return;
    setUploading(true);
    setUploadError('');
    try {
      const id = await createPreview(file);
      const next = await getSummary(id);
      setFilter('all');
      setPage(1);
      setRowsLoading(true);
      setSummary(next);
      setOutdated(false);
      setApplyError('');
      setConfirming(false);
      setApplyResult(null);
    } catch (error: unknown) {
      setUploadError(error instanceof Error ? error.message : 'Could not create the preview.');
    } finally {
      setUploading(false);
    }
  }

  function onPreview(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    void buildPreview();
  }

  async function onApply() {
    if (!summary || applying || outdated || applyResult) return;
    setApplying(true);
    setApplyError('');
    try {
      const result = await applyPreview(summary.id);
      setApplyResult(result);
      setConfirming(false);
    } catch (error: unknown) {
      if (error instanceof ApiError && error.status === 409 && error.resultStatus === 'outdated') {
        setOutdated(true);
        setConfirming(false);
      } else {
        setApplyError(error instanceof Error ? error.message : 'Could not apply the import.');
      }
    } finally {
      setApplying(false);
    }
  }

  function changeFilter(next: ActionFilter) {
    if (next === filter && page === 1) return;
    setRowsLoading(true);
    setPageData(null);
    setFilter(next);
    setPage(1);
  }

  function changePage(next: number) {
    setRowsLoading(true);
    setPageData(null);
    setPage(next);
  }

  function reset() {
    setSummary(null);
    setPageData(null);
    setRowsError('');
    setFile(null);
    setUploadError('');
    setFilter('all');
    setPage(1);
    setApplyError('');
    setConfirming(false);
    setOutdated(false);
    setApplyResult(null);
    if (inputRef.current) inputRef.current.value = '';
  }

  const totalPages = Math.max(1, Math.ceil((pageData?.total ?? 0) / 10));
  const rangeStart = pageData && pageData.total > 0 ? (pageData.page - 1) * pageData.limit + 1 : 0;
  const rangeEnd = pageData ? Math.min(pageData.page * pageData.limit, pageData.total) : 0;

  return (
    <div className="app-shell">
      <header className="topbar">
        <div className="topbar-inner">
          <a className="brand" href="/" aria-label="Enrolment Sync home">
            <span className="brand-mark"><Icon><path d="M7 7h10l-3-3m3 3-3 3M17 17H7l3 3m-3-3 3-3" /></Icon></span>
            <span>enrolment<span className="brand-light">sync</span></span>
          </a>
          <div className="workspace-label"><span className="workspace-dot" /> Import workspace</div>
        </div>
      </header>

      <main className="main-content">
        <div className="page-heading">
          <div>
            <p className="eyebrow"><span /> ENROLMENT MANAGEMENT</p>
            <h1>Enrolments, in sync<span className="heading-dot">.</span></h1>
            <p className="page-intro">Bring your SIS data up to date, with a clear view of every change.</p>
          </div>
          <div className="heading-note"><Icon><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z" /><path d="m9 12 2 2 4-4" /></Icon><span>Review before<br /><strong>anything changes</strong></span></div>
        </div>

        <nav className="steps" aria-label="Import progress">
          <div className={`step ${!summary ? 'active' : 'complete'}`}><span className="step-number">{summary ? '✓' : '01'}</span><span><strong>Add your file</strong><small>Upload a CSV export</small></span></div>
          <span className="step-line" />
          <div className={`step ${applyResult ? 'complete' : summary ? 'active' : ''}`}><span className="step-number">{applyResult ? '✓' : '02'}</span><span><strong>Review changes</strong><small>Check the preview</small></span></div>
          <span className="step-line" />
          <div className={`step ${applyResult ? 'active' : ''}`}><span className="step-number">03</span><span><strong>Apply import</strong><small>Sync enrolments</small></span></div>
        </nav>

        {!summary ? (
          <section className="upload-layout" aria-labelledby="upload-title">
            <div className="upload-card panel">
              <div className="section-kicker"><span className="section-number">01</span> YOUR SOURCE FILE</div>
              <h2 id="upload-title">Start with your SIS export</h2>
              <p className="section-intro">Upload an enrolment CSV to see what will change before it is applied.</p>
              <form onSubmit={onPreview}>
                <label className={`dropzone ${dragging ? 'dragging' : ''} ${file ? 'has-file' : ''}`}
                  onDragOver={(event) => { event.preventDefault(); if (!uploading) setDragging(true); }}
                  onDragLeave={() => setDragging(false)} onDrop={onDrop}>
                  <input ref={inputRef} type="file" accept=".csv,text/csv" onChange={onFileChange} disabled={uploading} />
                  <span className="upload-symbol">{file ? <FileIcon /> : <UploadIcon />}</span>
                  <strong>{file ? file.name : 'Choose a CSV file or drag it here'}</strong>
                  <span>{file ? `${(file.size / 1024).toFixed(1)} KB · Ready to preview` : 'We’ll check your file before anything is applied.'}</span>
                  <span className="choose-link">{file ? 'Choose a different file' : 'Browse files'} <span aria-hidden="true">↗</span></span>
                </label>
                {uploadError && <div className="notice error-notice" role="alert">{uploadError}</div>}
                <div className="upload-footer">
                  <span><Icon><path d="M12 8v4m0 4h.01" /><circle cx="12" cy="12" r="9" /></Icon> CSV files up to 100 MiB</span>
                  <button className="primary-button" type="submit" disabled={!file || uploading}>
                    {uploading ? 'Creating preview…' : 'Preview import'} {!uploading && <ArrowIcon />}
                  </button>
                </div>
              </form>
            </div>
            <aside className="guide-card" aria-label="Import guide">
              <div className="guide-icon"><Icon><path d="M8 3h8l4 4v12a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z" /><path d="M8 11h8M8 15h8M8 7h3" /></Icon></div>
              <p className="eyebrow guide-kicker">BEFORE YOU BEGIN</p>
              <h3>A little preparation<br />goes a long way.</h3>
              <p>Your export should include the required person, course, role, status and date fields.</p>
              <div className="guide-divider" />
              <div className="guide-tip"><span>01</span><p>We validate each record and show problems by row.</p></div>
              <div className="guide-tip"><span>02</span><p>Review the proposed changes before applying them.</p></div>
              <div className="guide-tip"><span>03</span><p>Invalid and conflicting records are excluded from apply.</p></div>
            </aside>
          </section>
        ) : (
          <section className="preview-section" aria-labelledby="preview-title">
            <div className="preview-heading">
              <div><div className="section-kicker"><span className="section-number">{applyResult ? '03' : '02'}</span> {applyResult ? 'IMPORT RESULT' : 'PREVIEW READY'}</div><h2 id="preview-title">{applyResult ? 'Import complete' : 'Review your import'}</h2><p className="section-intro">{applyResult ? 'The preview results remain available below.' : 'Check the results below before any changes are applied.'}</p></div>
              <button type="button" className="text-button" onClick={reset} disabled={applying || uploading}>← Choose another file</button>
            </div>
            <div className="file-strip"><span className="file-strip-icon"><FileIcon /></span><div><strong>{summary.filename}</strong><small>{summary.total.toLocaleString()} records in this preview</small></div><span className="preview-tag"><span /> {applyResult ? 'Applied' : outdated ? 'Outdated' : 'Preview only'}</span></div>
            <div className="apply-panel panel" aria-label="Import actions">
              {applyResult ? (
                <div role="status"><h3>{applyResult.already_applied ? 'This preview was already applied' : 'Import applied'}</h3><p>{applyResult.already_applied ? 'No additional changes were made.' : applyResult.domain_changed ? 'Eligible changes have been applied.' : 'No enrolment changes were needed.'} Skipped and conflicting records were not applied.</p></div>
              ) : outdated ? (
                <div role="alert"><h3>This preview is outdated</h3><p>Another import changed the data. No changes from this preview were applied. Create a fresh preview before applying.</p></div>
              ) : (
                <div><h3>Ready to apply?</h3><p>Eligible records will be applied together. Skipped and conflicting records will not be applied.</p></div>
              )}
              {uploadError && outdated && <div className="notice error-notice" role="alert">{uploadError}</div>}
              {applyError && <div className="notice error-notice" role="alert">{applyError} If the connection was interrupted, retrying is safe: the server will report if this preview was already applied.</div>}
              <div className="apply-actions">
                <a className="secondary-button" href={`/api/imports/${summary.id}/rejects.csv`} download="rejects.csv">Download rejects.csv</a>
                {outdated ? <button type="button" className="primary-button" onClick={() => void buildPreview()} disabled={uploading}>{uploading ? 'Creating preview…' : 'Create fresh preview'}</button> :
                  !applyResult && !confirming ? <button type="button" className="primary-button" onClick={() => setConfirming(true)}>Apply import</button> : null}
              </div>
              {confirming && !outdated && !applyResult && <div className="confirmation" role="group" aria-label="Confirm import"><p>Apply this preview to the database?</p><div><button type="button" className="secondary-button" onClick={() => { setConfirming(false); setApplyError(''); }} disabled={applying}>Cancel</button><button type="button" className="primary-button" onClick={() => void onApply()} disabled={applying}>{applying ? 'Applying…' : 'Confirm apply'}</button></div></div>}
            </div>
            <div className="summary-grid" aria-label="Filter by result">
              {actions.map((item) => (
                <button type="button" key={item.key} className={`summary-card ${item.key} ${filter === item.key ? 'selected' : ''}`}
                  onClick={() => changeFilter(item.key)} aria-pressed={filter === item.key}>
                  <span className="summary-top"><span className="summary-dot" /> {item.label}</span>
                  <strong>{summary.counts[item.key].toLocaleString()}</strong><small>{item.description}</small>
                </button>
              ))}
            </div>
            <div className="results-panel panel">
              <div className="results-heading"><div><h3>Record details</h3><p>{applyResult ? 'These are the classifications from the applied preview.' : 'Each result explains what will happen and why.'}</p></div>
                <div className="filter-control"><label htmlFor="action-filter">Show</label><select id="action-filter" value={filter} onChange={(event) => changeFilter(event.target.value as ActionFilter)}><option value="all">All results</option>{actions.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}</select></div>
              </div>
              {rowsError ? <div className="table-message" role="alert"><p>{rowsError}</p><button className="text-button" onClick={() => { setRowsLoading(true); setRetryKey((value) => value + 1); }}>Try again</button></div> :
                rowsLoading || !pageData ? <div className="table-message" role="status">Loading preview rows…</div> :
                  pageData.rows.length === 0 ? <div className="table-message"><strong>No records to show</strong><p>Try a different result filter.</p></div> : (
                    <div className="table-scroll"><table><thead><tr><th scope="col">Record</th><th scope="col">Person</th><th scope="col">Course / role</th><th scope="col">Result</th><th scope="col">Reason</th><th scope="col">Changes</th></tr></thead>
                      <tbody>{pageData.rows.map((row) => <tr key={row.line}><td className="record-number">{String(row.line).padStart(2, '0')}</td><td><strong>{[row.first_name, row.last_name].filter(Boolean).join(' ') || 'Not available'}</strong><span className="cell-subtitle">{row.email ?? 'Details unavailable'}</span></td><td><strong>{row.course_code ?? '—'}</strong><span className="cell-subtitle">{row.role ?? '—'}</span></td><td><span className={`result-badge ${row.action}`}><span />{actions.find((item) => item.key === row.action)?.label ?? row.action}</span></td><td className="reason-cell">{reasons[row.reason] ?? row.reason}</td><td><RowDetails row={row} /></td></tr>)}</tbody>
                    </table></div>
                  )}
              {pageData && !rowsError && <div className="pagination"><span>Showing <strong>{rangeStart}–{rangeEnd}</strong> of <strong>{pageData.total.toLocaleString()}</strong> records</span><div><button type="button" onClick={() => changePage(page - 1)} disabled={page <= 1 || rowsLoading} aria-label="Previous page">←</button><span>Page {page} of {totalPages}</span><button type="button" onClick={() => changePage(page + 1)} disabled={page >= totalPages || rowsLoading} aria-label="Next page">→</button></div></div>}
            </div>
          </section>
        )}
        <footer className="footer"><span>ENROLMENT SYNC <span className="footer-dot">•</span> SIS IMPORT WORKSPACE</span><span>Thoughtful changes, clear results.</span></footer>
      </main>
    </div>
  );
}

export default App;

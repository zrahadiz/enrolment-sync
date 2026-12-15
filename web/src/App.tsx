import { useEffect, useRef, useState } from 'react';
import type { ChangeEvent, DragEvent, FormEvent } from 'react';
import { ApiError, applyPreview, createPreview, getRows, getSummary } from './api';
import type { ActionFilter, ApplyResult, ImportSummary, PreviewPage } from './api';
import { ApplyPanel } from './components/ApplyPanel';
import { FileIcon, Icon } from './components/Icons';
import { PreviewResults } from './components/PreviewResults';
import { UploadPanel } from './components/UploadPanel';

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

  function retryRows() {
    setRowsLoading(true);
    setRetryKey((value) => value + 1);
  }

  function cancelApply() {
    setConfirming(false);
    setApplyError('');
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
          <UploadPanel
            file={file} dragging={dragging} setDragging={setDragging} uploading={uploading} uploadError={uploadError}
            inputRef={inputRef} onFileChange={onFileChange} onDrop={onDrop} onPreview={onPreview}
          />
        ) : (
          <section className="preview-section" aria-labelledby="preview-title">
            <div className="preview-heading">
              <div>
                <div className="section-kicker">
                  <span className="section-number">{applyResult ? '03' : '02'}</span>
                  {applyResult ? 'IMPORT RESULT' : 'PREVIEW READY'}
                </div>
                <h2 id="preview-title">{applyResult ? 'Import complete' : 'Review your import'}</h2>
                <p className="section-intro">
                  {applyResult ? 'The preview results remain available below.' : 'Check the results below before any changes are applied.'}
                </p>
              </div>
              <button type="button" className="text-button" onClick={reset} disabled={applying || uploading}>
                ← Choose another file
              </button>
            </div>
            <div className="file-strip">
              <span className="file-strip-icon"><FileIcon /></span>
              <div><strong>{summary.filename}</strong><small>{summary.total.toLocaleString()} records in this preview</small></div>
              <span className="preview-tag"><span /> {applyResult ? 'Applied' : outdated ? 'Outdated' : 'Preview only'}</span>
            </div>
            <ApplyPanel
              summary={summary} applyResult={applyResult} outdated={outdated} uploadError={uploadError}
              applyError={applyError} uploading={uploading} confirming={confirming} applying={applying}
              buildPreview={buildPreview} onApply={onApply}
              onRequestApply={() => setConfirming(true)}
              onCancelApply={cancelApply}
            />
            <PreviewResults
              summary={summary} filter={filter} changeFilter={changeFilter} applyResult={applyResult}
              rowsError={rowsError} rowsLoading={rowsLoading} pageData={pageData} page={page}
              changePage={changePage} retryRows={retryRows}
            />
          </section>
        )}
        <footer className="footer"><span>ENROLMENT SYNC <span className="footer-dot">•</span> SIS IMPORT WORKSPACE</span><span>Thoughtful changes, clear results.</span></footer>
      </main>
    </div>
  );
}

export default App;

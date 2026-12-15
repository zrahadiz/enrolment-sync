import { useState } from 'react';
import type { FormEvent } from 'react';
import { createPreview, getNextConflict, getSummary, resolveConflict } from './api';
import type { ConflictGroup, ImportSummary } from './api';
import { ApplyPanel } from './components/ApplyPanel';
import { ConflictDialog } from './components/ConflictDialog';
import { FileIcon, Icon } from './components/Icons';
import { PreviewResults } from './components/PreviewResults';
import { UploadPanel } from './components/UploadPanel';
import { useApplyPreview } from './useApplyPreview';
import { usePreviewRows } from './usePreviewRows';

function App() {
  const [file, setFile] = useState<File | null>(null);
  const [uploading, setUploading] = useState(false);
  const [uploadError, setUploadError] = useState('');
  const [summary, setSummary] = useState<ImportSummary | null>(null);
  const [resolving, setResolving] = useState(false);
  const [conflict, setConflict] = useState<ConflictGroup | null>(null);
  const [conflictLoading, setConflictLoading] = useState(false);
  const [conflictError, setConflictError] = useState('');
  const {
    confirming, applying, applyError, outdated, applyResult,
    requestApply, cancelApply, resetApply, onApply,
  } = useApplyPreview(summary?.id ?? null);
  const acceptedRows = usePreviewRows(resolving ? null : summary, 'accepted');
  const rejectedRows = usePreviewRows(resolving ? null : summary, 'rejected');

  async function loadConflict(id: number, page = 1) {
    setConflictLoading(true);
    setConflictError('');
    try {
      const result = await getNextConflict(id, page);
      if (result.conflict) {
        setConflict(result.conflict);
      } else {
        const refreshed = await getSummary(id);
        acceptedRows.prepareForPreview();
        rejectedRows.prepareForPreview();
        setSummary(refreshed);
        setConflict(null);
        setResolving(false);
      }
    } catch (error: unknown) {
      setConflictError(error instanceof Error ? error.message : 'Could not load conflicts.');
    } finally {
      setConflictLoading(false);
    }
  }

  async function chooseConflict(line: number) {
    if (!summary || !conflict || conflictLoading) return;
    setConflictLoading(true);
    setConflictError('');
    try {
      await resolveConflict(summary.id, conflict.group_line, line);
      setConflict(null);
      await loadConflict(summary.id);
    } catch (error: unknown) {
      setConflictError(error instanceof Error ? error.message : 'Could not save the choice.');
      setConflictLoading(false);
    }
  }

  function chooseFile(next: File | null) {
    setUploadError('');
    if (next && next.size > 100 * 1024 * 1024) {
      setFile(null);
      setUploadError('The file must be 100 MiB or smaller.');
      return;
    }
    setFile(next);
  }

  async function buildPreview() {
    if (!file || uploading) return;
    setUploading(true);
    setUploadError('');
    try {
      const id = await createPreview(file);
      const next = await getSummary(id);
      acceptedRows.prepareForPreview();
      rejectedRows.prepareForPreview();
      setSummary(next);
      if (next.counts.conflict > 0) {
        setResolving(true);
        void loadConflict(id);
      }
      resetApply();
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

  function reset() {
    setSummary(null);
    setResolving(false);
    setConflict(null);
    setConflictError('');
    acceptedRows.clearRows();
    rejectedRows.clearRows();
    setFile(null);
    setUploadError('');
    resetApply();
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
            file={file} uploading={uploading} uploadError={uploadError}
            onChooseFile={chooseFile} onPreview={onPreview}
          />
        ) : resolving ? (
          <ConflictDialog key={conflict?.group_line ?? 'loading'} group={conflict} loading={conflictLoading}
            error={conflictError} onSelect={(line) => void chooseConflict(line)}
            onPage={(page) => void loadConflict(summary.id, page)} onRetry={() => void loadConflict(summary.id)}
            onCancel={reset} />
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
              onRequestApply={requestApply}
              onCancelApply={cancelApply}
            />
            <PreviewResults
              summary={summary} acceptedRows={acceptedRows} rejectedRows={rejectedRows} applyResult={applyResult}
            />
          </section>
        )}
        <footer className="footer"><span>ENROLMENT SYNC <span className="footer-dot">•</span> SIS IMPORT WORKSPACE</span><span>Thoughtful changes, clear results.</span></footer>
      </main>
    </div>
  );
}

export default App;

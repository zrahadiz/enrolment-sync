import { useState } from 'react';
import type { ApplyResult, ImportSummary } from '../api';

interface ApplyPanelProps {
  summary: ImportSummary;
  applyResult: ApplyResult | null;
  outdated: boolean;
  uploadError: string;
  applyError: string;
  uploading: boolean;
  confirming: boolean;
  applying: boolean;
  removalsReady: boolean;
  buildPreview: () => Promise<void>;
  onApply: (confirmEmptySnapshot?: boolean) => Promise<void>;
  onRequestApply: () => void;
  onCancelApply: () => void;
}

export function ApplyPanel({
  summary, applyResult, outdated, uploadError, applyError, uploading, confirming, applying, removalsReady,
  buildPreview, onApply, onRequestApply, onCancelApply,
}: ApplyPanelProps) {
  const [emptyConfirmed, setEmptyConfirmed] = useState(false);
  const emptySnapshot = summary.snapshot_preview?.status === 'empty';
  let resultMessage = '';
  if (applyResult) {
    if (applyResult.already_applied) {
      resultMessage = 'No additional changes were made.';
    } else if (applyResult.domain_changed) {
      resultMessage = 'Eligible changes have been applied.';
    } else {
      resultMessage = 'No enrolment changes were needed.';
    }
  }

  return (
    <div className="apply-panel panel" aria-label="Import actions">
      {applyResult ? (
        <div role="status">
          <h3>{applyResult.already_applied ? 'This preview was already applied' : 'Import applied'}</h3>
          <p>{resultMessage} {applyResult.removed > 0 && `${applyResult.removed.toLocaleString()} enrolments removed.`} Skipped and conflicting records were not applied.</p>
        </div>
      ) : outdated ? (
        <div role="alert">
          <h3>This preview is outdated</h3>
          <p>The data or preview rules have changed. No changes from this preview were applied. Create a fresh preview before applying.</p>
        </div>
      ) : (
        <div>
          <h3>Ready to apply?</h3>
          <p>Eligible records will be applied together. Skipped and conflicting records will not be applied.</p>
          <p>Check that this file is a current, complete snapshot before applying.</p>
          {summary.snapshot_preview?.status === 'allowed' && <p>{summary.snapshot_preview.total.toLocaleString()} unmatched enrolments will be removed.</p>}
          {summary.snapshot_preview?.status === 'withheld' && <p>Unmatched enrolments will be kept because this file has rejected or stale records.</p>}
          {!removalsReady && <p>Load the unmatched enrolments below before applying.</p>}
        </div>
      )}

      {uploadError && outdated && <div className="notice error-notice" role="alert">{uploadError}</div>}
      {applyError && (
        <div className="notice error-notice" role="alert">
          {applyError} If the connection was interrupted, retrying is safe: the server will report if this preview was already applied.
        </div>
      )}

      <div className="apply-actions">
        <a className="secondary-button" href={`/api/imports/${summary.id}/rejects.csv`} download="rejects.csv">
          Download rejects.csv
        </a>
        {outdated ? (
          <button type="button" className="primary-button" onClick={() => void buildPreview()} disabled={uploading}>
            {uploading ? 'Creating preview…' : 'Create fresh preview'}
          </button>
        ) : !applyResult && !confirming ? (
          <button type="button" className="primary-button" onClick={onRequestApply} disabled={!removalsReady}>Apply import</button>
        ) : null}
      </div>

      {confirming && !outdated && !applyResult && (
        <div className="confirmation" role="group" aria-label="Confirm import">
          <p>Apply this preview to the database?</p>
          {emptySnapshot && <label className="empty-confirmation">
            <input type="checkbox" checked={emptyConfirmed} onChange={(event) => setEmptyConfirmed(event.target.checked)} />
            <span>I understand this empty file will remove all {summary.snapshot_preview?.total.toLocaleString()} existing enrolments.</span>
          </label>}
          <div>
            <button type="button" className="secondary-button" onClick={() => { setEmptyConfirmed(false); onCancelApply(); }} disabled={applying}>
              Cancel
            </button>
            <button type="button" className="primary-button" onClick={() => void onApply(emptySnapshot && emptyConfirmed)} disabled={applying || !removalsReady || (emptySnapshot && !emptyConfirmed)}>
              {applying ? 'Applying…' : 'Confirm apply'}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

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
  buildPreview: () => Promise<void>;
  onApply: () => Promise<void>;
  onRequestApply: () => void;
  onCancelApply: () => void;
}

export function ApplyPanel({
  summary, applyResult, outdated, uploadError, applyError, uploading, confirming, applying,
  buildPreview, onApply, onRequestApply, onCancelApply,
}: ApplyPanelProps) {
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
          <p>{resultMessage} Skipped and conflicting records were not applied.</p>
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
          <button type="button" className="primary-button" onClick={onRequestApply}>Apply import</button>
        ) : null}
      </div>

      {confirming && !outdated && !applyResult && (
        <div className="confirmation" role="group" aria-label="Confirm import">
          <p>Apply this preview to the database?</p>
          <div>
            <button type="button" className="secondary-button" onClick={onCancelApply} disabled={applying}>
              Cancel
            </button>
            <button type="button" className="primary-button" onClick={() => void onApply()} disabled={applying}>
              {applying ? 'Applying…' : 'Confirm apply'}
            </button>
          </div>
        </div>
      )}
    </div>
  );
}

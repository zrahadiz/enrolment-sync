import { useEffect, useState } from 'react';
import { getRemovals } from '../api';
import type { ApplyResult, ImportSummary, RemovalPage } from '../api';

export function RemovalPreview({ summary, applyResult = null, onReadyChange }: {
  summary: ImportSummary; applyResult?: ApplyResult | null; onReadyChange?: (ready: boolean) => void;
}) {
  const [page, setPage] = useState(1);
  const [data, setData] = useState<RemovalPage | null>(null);
  const [error, setError] = useState('');
  const [retry, setRetry] = useState(0);
  const snapshot = summary.snapshot_preview;

  useEffect(() => {
    if (!snapshot || snapshot.total === 0) return;
    const controller = new AbortController();
    onReadyChange?.(false);
    setData(null);
    setError('');
    getRemovals(summary.id, page, controller.signal)
      .then((result) => {
        if (controller.signal.aborted) return;
        if (result.status !== snapshot.status || result.total !== snapshot.total || result.rows.length === 0) {
          throw new Error('Removal preview is incomplete. Try again.');
        }
        setData(result);
        onReadyChange?.(true);
      })
      .catch((reason: unknown) => {
        if (!controller.signal.aborted) {
          setError(reason instanceof Error ? reason.message : 'Could not load records.');
          onReadyChange?.(false);
        }
      });
    return () => controller.abort();
  }, [summary.id, snapshot?.status, snapshot?.total, page, retry, onReadyChange]);

  return (
    <section className="results-panel panel result-group" aria-labelledby="removal-preview-title">
      <div className="results-heading">
        <div>
          <h3 id="removal-preview-title">Enrolments without a valid matching record</h3>
          {snapshot?.status === 'allowed' && <p>{applyResult ? 'These enrolments were in the removal preview.' : 'These enrolments will be removed when this preview is applied.'}</p>}
          {!snapshot && <p>A removal preview is not available for this import. Create a fresh preview.</p>}
          {snapshot?.status === 'withheld' && <p>Removals are withheld because the file contains rejected or stale rows.</p>}
          {snapshot?.status === 'empty' && <p>This file has no data records; it would affect every existing enrolment.</p>}
          {snapshot && <p>{snapshot.total.toLocaleString()} existing enrolments have no matching validated record.</p>}
        </div>
      </div>
      {error ? <div className="table-message" role="alert"><p>{error}</p>
        <button type="button" className="text-button" onClick={() => setRetry((value) => value + 1)}>Try again</button>
      </div> : snapshot && snapshot.total > 0 && !data ? (
        <div className="table-message" role="status">Loading unmatched enrolments…</div>
      ) : data && data.rows.length > 0 ? (
        <>
          <div className="table-scroll"><table aria-label="Unmatched enrolments">
            <thead><tr><th scope="col">Person</th><th scope="col">Course</th><th scope="col">Role</th><th scope="col">Status</th></tr></thead>
            <tbody>{data.rows.map((row) => <tr key={row.enrolment_id}>
              <td><strong>{row.first_name} {row.last_name}</strong><span className="cell-subtitle">{row.email}</span></td>
              <td>{row.course_code}</td><td>{row.role}</td><td>{row.status}</td>
            </tr>)}</tbody>
          </table></div>
          <div className="pagination"><span>{data.total.toLocaleString()} unmatched enrolments</span><div>
            <button type="button" aria-label="Previous unmatched enrolments page" disabled={page <= 1} onClick={() => { onReadyChange?.(false); setPage(page - 1); }}>←</button>
            <span>Page {page} of {Math.ceil(data.total / data.limit)}</span>
            <button type="button" aria-label="Next unmatched enrolments page" disabled={page * data.limit >= data.total} onClick={() => { onReadyChange?.(false); setPage(page + 1); }}>→</button>
          </div></div>
        </>
      ) : null}
    </section>
  );
}

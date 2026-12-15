import type { ActionFilter, ApplyResult, ImportSummary, PreviewGroup, PreviewRow } from '../api';
import type { usePreviewRows } from '../usePreviewRows';
import { actions, reasons } from './importLabels';
import { RowDetails } from './RowDetails';

type RowState = ReturnType<typeof usePreviewRows>;

interface PreviewResultsProps {
  summary: ImportSummary;
  acceptedRows: RowState;
  rejectedRows: RowState;
  applyResult: ApplyResult | null;
}

function ResultTable({ rows, label }: { rows: PreviewRow[]; label: string }) {
  return (
    <div className="table-scroll">
      <table aria-label={label}>
        <thead>
          <tr>
            <th scope="col">Record</th><th scope="col">Person</th><th scope="col">Course / role</th>
            <th scope="col">Result</th><th scope="col">Reason</th><th scope="col">Changes</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => {
            const firstName = row.raw_fields?.first_name ?? row.first_name;
            const lastName = row.raw_fields?.last_name ?? row.last_name;
            const email = row.raw_fields?.email ?? row.email;
            const course = row.raw_fields?.course_code ?? row.course_code;
            const role = row.raw_fields?.role ?? row.role;
            return (
              <tr key={row.line}>
                <td className="record-number">{String(row.line).padStart(2, '0')}</td>
                <td>
                  <strong>{[firstName, lastName].filter(Boolean).join(' ') || 'Not available'}</strong>
                  <span className="cell-subtitle">{email ?? 'Details unavailable'}</span>
                </td>
                <td>
                  <strong>{course ?? '—'}</strong>
                  <span className="cell-subtitle">{role ?? '—'}</span>
                </td>
                <td>
                  <span className={`result-badge ${row.action}`}>
                    <span />{actions.find((item) => item.key === row.action)?.label ?? row.action}
                  </span>
                </td>
                <td className="reason-cell">{reasons[row.reason] ?? row.reason}</td>
                <td><RowDetails row={row} /></td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

function ResultPanel({ group, state, applyResult }: {
  group: PreviewGroup; state: RowState; applyResult: ApplyResult | null;
}) {
  const accepted = group === 'accepted';
  const title = accepted ? 'Accepted records' : 'Rejected records';
  const { filter, page, pageData, rowsLoading, rowsError, changeFilter, changePage, retryRows } = state;
  const groupActions = actions.filter((item) => accepted
    ? ['create', 'update', 'unchanged'].includes(item.key)
    : ['skip', 'conflict'].includes(item.key));
  const totalPages = Math.max(1, Math.ceil((pageData?.total ?? 0) / 10));
  const rangeStart = pageData && pageData.total > 0 ? (pageData.page - 1) * pageData.limit + 1 : 0;
  const rangeEnd = pageData ? Math.min(pageData.page * pageData.limit, pageData.total) : 0;

  return (
    <section className="results-panel panel result-group" aria-label={title}>
      <div className="results-heading">
        <div>
          <h3>{title}</h3>
          <p>{accepted
            ? (applyResult ? 'Eligible records from the applied preview.' : 'Records eligible for this import.')
            : 'Skipped and conflicting records will not be applied.'}</p>
        </div>
        <div className="filter-control">
          <label htmlFor={`action-filter-${group}`}>Show</label>
          <select id={`action-filter-${group}`} value={filter}
            onChange={(event) => changeFilter(event.target.value as ActionFilter)}>
            <option value="all">All {accepted ? 'accepted' : 'rejected'}</option>
            {groupActions.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}
          </select>
        </div>
      </div>

      {rowsError ? (
        <div className="table-message" role="alert">
          <p>{rowsError}</p><button className="text-button" onClick={retryRows}>Try again</button>
        </div>
      ) : rowsLoading || !pageData ? (
        <div className="table-message" role="status">Loading {group} records…</div>
      ) : pageData.rows.length === 0 ? (
        <div className="table-message"><strong>No {group} records to show</strong><p>Try a different result filter.</p></div>
      ) : (
        <ResultTable rows={pageData.rows} label={title} />
      )}

      {pageData && !rowsError && (
        <div className="pagination">
          <span>Showing <strong>{rangeStart}–{rangeEnd}</strong> of <strong>{pageData.total.toLocaleString()}</strong> records</span>
          <div>
            <button type="button" onClick={() => changePage(page - 1)} disabled={page <= 1 || rowsLoading} aria-label={`Previous ${group} page`}>←</button>
            <span>Page {page} of {totalPages}</span>
            <button type="button" onClick={() => changePage(page + 1)} disabled={page >= totalPages || rowsLoading} aria-label={`Next ${group} page`}>→</button>
          </div>
        </div>
      )}
    </section>
  );
}

export function PreviewResults({ summary, acceptedRows, rejectedRows, applyResult }: PreviewResultsProps) {
  return (
    <>
      <div className="summary-grid" aria-label="Filter by result">
        {actions.map((item) => {
          const state = item.key === 'skip' || item.key === 'conflict' ? rejectedRows : acceptedRows;
          return (
            <button type="button" key={item.key} className={`summary-card ${item.key} ${state.filter === item.key ? 'selected' : ''}`}
              onClick={() => state.changeFilter(item.key)} aria-pressed={state.filter === item.key}>
              <span className="summary-top"><span className="summary-dot" /> {item.label}</span>
              <strong>{summary.counts[item.key].toLocaleString()}</strong><small>{item.description}</small>
            </button>
          );
        })}
      </div>
      <ResultPanel group="accepted" state={acceptedRows} applyResult={applyResult} />
      <ResultPanel group="rejected" state={rejectedRows} applyResult={applyResult} />
    </>
  );
}

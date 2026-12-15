import type { ActionFilter, ApplyResult, ImportSummary, PreviewPage, PreviewRow } from '../api';
import { actions, reasons } from './importLabels';
import { RowDetails } from './RowDetails';

interface PreviewResultsProps {
  summary: ImportSummary;
  filter: ActionFilter;
  changeFilter: (filter: ActionFilter) => void;
  applyResult: ApplyResult | null;
  rowsError: string;
  rowsLoading: boolean;
  pageData: PreviewPage | null;
  page: number;
  changePage: (page: number) => void;
  retryRows: () => void;
}

function ResultTable({ rows }: { rows: PreviewRow[] }) {
  return (
    <div className="table-scroll">
      <table>
        <thead>
          <tr>
            <th scope="col">Record</th><th scope="col">Person</th><th scope="col">Course / role</th>
            <th scope="col">Result</th><th scope="col">Reason</th><th scope="col">Changes</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => (
            <tr key={row.line}>
              <td className="record-number">{String(row.line).padStart(2, '0')}</td>
              <td>
                <strong>{[row.first_name, row.last_name].filter(Boolean).join(' ') || 'Not available'}</strong>
                <span className="cell-subtitle">{row.email ?? 'Details unavailable'}</span>
              </td>
              <td>
                <strong>{row.course_code ?? '—'}</strong>
                <span className="cell-subtitle">{row.role ?? '—'}</span>
              </td>
              <td>
                <span className={`result-badge ${row.action}`}>
                  <span />{actions.find((item) => item.key === row.action)?.label ?? row.action}
                </span>
              </td>
              <td className="reason-cell">{reasons[row.reason] ?? row.reason}</td>
              <td><RowDetails row={row} /></td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

export function PreviewResults({
  summary, filter, changeFilter, applyResult, rowsError, rowsLoading, pageData, page, changePage, retryRows,
}: PreviewResultsProps) {
  const totalPages = Math.max(1, Math.ceil((pageData?.total ?? 0) / 10));
  const rangeStart = pageData && pageData.total > 0 ? (pageData.page - 1) * pageData.limit + 1 : 0;
  const rangeEnd = pageData ? Math.min(pageData.page * pageData.limit, pageData.total) : 0;

  return (
    <>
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
        <div className="results-heading">
          <div>
            <h3>Record details</h3>
            <p>{applyResult ? 'These are the classifications from the applied preview.' : 'Each result explains what will happen and why.'}</p>
          </div>
          <div className="filter-control">
            <label htmlFor="action-filter">Show</label>
            <select id="action-filter" value={filter} onChange={(event) => changeFilter(event.target.value as ActionFilter)}>
              <option value="all">All results</option>
              {actions.map((item) => <option key={item.key} value={item.key}>{item.label}</option>)}
            </select>
          </div>
        </div>

        {rowsError ? (
          <div className="table-message" role="alert"><p>{rowsError}</p><button className="text-button" onClick={retryRows}>Try again</button></div>
        ) : rowsLoading || !pageData ? (
          <div className="table-message" role="status">Loading preview rows…</div>
        ) : pageData.rows.length === 0 ? (
          <div className="table-message"><strong>No records to show</strong><p>Try a different result filter.</p></div>
        ) : (
          <ResultTable rows={pageData.rows} />
        )}

        {pageData && !rowsError && (
          <div className="pagination">
            <span>Showing <strong>{rangeStart}–{rangeEnd}</strong> of <strong>{pageData.total.toLocaleString()}</strong> records</span>
            <div>
              <button type="button" onClick={() => changePage(page - 1)} disabled={page <= 1 || rowsLoading} aria-label="Previous page">←</button>
              <span>Page {page} of {totalPages}</span>
              <button type="button" onClick={() => changePage(page + 1)} disabled={page >= totalPages || rowsLoading} aria-label="Next page">→</button>
            </div>
          </div>
        )}
      </div>
    </>
  );
}

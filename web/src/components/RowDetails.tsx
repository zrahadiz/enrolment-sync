import type { PreviewRow } from '../api';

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

export function RowDetails({ row }: { row: PreviewRow }) {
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


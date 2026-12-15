import { useEffect, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import type { ConflictGroup } from '../api';

interface Props {
  group: ConflictGroup | null;
  loading: boolean;
  error: string;
  onSelect: (line: number) => void;
  onPage: (page: number) => void;
  onRetry: () => void;
  onCancel: () => void;
}

export function ConflictDialog({ group, loading, error, onSelect, onPage, onRetry, onCancel }: Props) {
  const [selected, setSelected] = useState<number | null>(null);
  const dialog = useRef<HTMLElement>(null);
  useEffect(() => { dialog.current?.focus(); }, []);
  function keepFocus(event: KeyboardEvent<HTMLElement>) {
    if (event.key !== 'Tab' || !dialog.current) return;
    const controls = dialog.current.querySelectorAll<HTMLElement>('button:not(:disabled), input:not(:disabled)');
    if (controls.length === 0) { event.preventDefault(); return; }
    const first = controls[0];
    const last = controls[controls.length - 1];
    if (event.shiftKey && (document.activeElement === first || document.activeElement === dialog.current)) {
      event.preventDefault(); last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault(); first.focus();
    }
  }
  return (
    <div className="conflict-overlay">
      <section ref={dialog} tabIndex={-1} onKeyDown={keepFocus} className="conflict-dialog"
        role="dialog" aria-modal="true" aria-labelledby="conflict-title">
        <h2 id="conflict-title">Choose the correct record</h2>
        <p>These records have different roles for the same person and course. Choose one to continue; the others will be rejected.</p>
        {error && <p role="alert">{error} <button type="button" onClick={onRetry}>Check status</button></p>}
        {loading && <p role="status">Loading conflict…</p>}
        {group && <>
          <p><strong>{group.email}</strong> · {group.course_code}</p>
          <fieldset disabled={loading}>
            <legend>Choose one of {group.total} records</legend>
            {group.rows.map((row) => <label className="conflict-choice" key={row.line}>
              <input type="radio" name="conflict-row" checked={selected === Number(row.line)}
                onChange={() => setSelected(Number(row.line))} />
              <span><strong>Record {row.line}: {row.role}</strong><br />
                {row.first_name} {row.last_name} · {row.status}<br />
                Starts: {row.starts_at} · Ends: {row.ends_at}<br />Updated: {row.source_updated_at}</span>
            </label>)}
          </fieldset>
          {group.total > group.limit && <div className="conflict-pagination">
            <button type="button" disabled={loading || group.page <= 1} onClick={() => onPage(group.page - 1)}>Previous</button>
            <span>Page {group.page} of {Math.ceil(group.total / group.limit)}</span>
            <button type="button" disabled={loading || group.page * group.limit >= group.total} onClick={() => onPage(group.page + 1)}>Next</button>
          </div>}
          <button type="button" className="primary-button" disabled={loading || selected === null}
            onClick={() => { if (selected !== null) onSelect(selected); }}>Use selected record</button>
        </>}
        <button type="button" className="text-button" disabled={loading} onClick={onCancel}>Choose another file</button>
      </section>
    </div>
  );
}

import { useState } from 'react';
import type { ChangeEvent, DragEvent, FormEvent } from 'react';
import { ArrowIcon, FileIcon, Icon, UploadIcon } from './Icons';

interface UploadPanelProps {
  file: File | null;
  uploading: boolean;
  uploadError: string;
  onChooseFile: (file: File | null) => void;
  onPreview: (event: FormEvent<HTMLFormElement>) => void;
}

export function UploadPanel({
  file, uploading, uploadError, onChooseFile, onPreview,
}: UploadPanelProps) {
  const [dragging, setDragging] = useState(false);

  function onDrop(event: DragEvent<HTMLLabelElement>) {
    event.preventDefault();
    setDragging(false);
    if (!uploading) onChooseFile(event.dataTransfer.files.item(0));
  }

  function onFileChange(event: ChangeEvent<HTMLInputElement>) {
    const selected = event.target.files?.item(0) ?? null;
    event.target.value = '';
    onChooseFile(selected);
  }

  return (
    <section className="upload-layout" aria-labelledby="upload-title">
      <div className="upload-card panel">
        <div className="section-kicker"><span className="section-number">01</span> YOUR SOURCE FILE</div>
        <h2 id="upload-title">Start with your SIS export</h2>
        <p className="section-intro">Upload an enrolment CSV to see what will change before it is applied.</p>
        <form onSubmit={onPreview}>
          <label className={`dropzone ${dragging ? 'dragging' : ''} ${file ? 'has-file' : ''}`}
            onDragOver={(event) => { event.preventDefault(); if (!uploading) setDragging(true); }}
            onDragLeave={() => setDragging(false)} onDrop={onDrop}>
            <input type="file" accept=".csv,text/csv" onChange={onFileChange} disabled={uploading} />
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
  );
}

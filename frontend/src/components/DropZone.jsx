import React, { useRef, useState } from 'react';
import { UploadCloud, FileArchive, ShieldCheck, AlertCircle } from 'lucide-react';
import { formatBytes, truncateHash } from '../services/format.js';

export default function DropZone({
  file,
  fingerprint,
  fingerprintMode,
  isHashing,
  hashingLabel,
  savedSession,
  disabled,
  onFileSelected,
  onDiscardSaved,
}) {
  const inputRef = useRef(null);
  const [dragging, setDragging] = useState(false);

  const handleFiles = (files) => {
    if (!files || files.length === 0) return;
    onFileSelected(files[0]);
  };

  const handleDrop = (e) => {
    e.preventDefault();
    setDragging(false);
    if (disabled) return;
    handleFiles(e.dataTransfer.files);
  };

  return (
    <div className="space-y-4">
      {savedSession && !file && (
        <div
          role="alert"
          className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3.5 flex flex-wrap items-center justify-between gap-3"
        >
          <div className="flex items-start gap-3">
            <AlertCircle className="w-5 h-5 text-amber-400 shrink-0 mt-0.5" />
            <div>
              <p className="text-sm font-medium text-amber-100">
                Incomplete upload found from previous session
              </p>
              <p className="text-xs text-amber-200/80 mt-0.5">
                <span className="font-mono">{savedSession.filename}</span> (
                {formatBytes(savedSession.total_size)}) &middot; ID{' '}
                <span className="font-mono">{truncateHash(savedSession.upload_id, 8, 4)}</span>
                . Reselect the exact same file below to verify its fingerprint and resume.
              </p>
            </div>
          </div>
          <div className="flex items-center gap-2">
            <button
              type="button"
              onClick={() => inputRef.current?.click()}
              className="px-3 py-1.5 rounded-lg text-xs font-medium bg-amber-500 text-slate-950 hover:bg-amber-400 transition"
            >
              Reselect File
            </button>
            <button
              type="button"
              onClick={onDiscardSaved}
              className="px-3 py-1.5 rounded-lg text-xs font-medium bg-slate-800 text-slate-200 hover:bg-slate-700 border border-slate-700 transition"
            >
              Discard
            </button>
          </div>
        </div>
      )}

      <div
        role="button"
        tabIndex={disabled ? -1 : 0}
        aria-label="Select or drop a ZIP archive"
        onDragOver={(e) => {
          e.preventDefault();
          if (!disabled) setDragging(true);
        }}
        onDragLeave={() => setDragging(false)}
        onDrop={handleDrop}
        onClick={() => !disabled && inputRef.current?.click()}
        onKeyDown={(e) => {
          if (!disabled && (e.key === 'Enter' || e.key === ' ')) {
            e.preventDefault();
            inputRef.current?.click();
          }
        }}
        className={`relative rounded-2xl border-2 border-dashed p-8 text-center transition cursor-pointer select-none ${
          disabled
            ? 'border-slate-800 bg-slate-900/30 opacity-60 cursor-not-allowed'
            : dragging
              ? 'border-indigo-400 bg-indigo-500/10 shadow-lg shadow-indigo-500/10'
              : 'border-slate-700/80 bg-slate-900/50 hover:border-indigo-500/60 hover:bg-slate-900/80'
        }`}
      >
        <input
          ref={inputRef}
          type="file"
          accept=".zip,application/zip,application/x-zip-compressed"
          className="hidden"
          disabled={disabled}
          onChange={(e) => {
            handleFiles(e.target.files);
            e.target.value = '';
          }}
        />

        {!file ? (
          <div className="flex flex-col items-center gap-3 py-2">
            <div className="w-14 h-14 rounded-2xl bg-slate-800/90 border border-slate-700 flex items-center justify-center text-indigo-400">
              <UploadCloud className="w-7 h-7" />
            </div>
            <div>
              <p className="text-base font-medium text-slate-100">
                Drop a <span className="text-indigo-400">.zip</span> archive here, or click to browse
              </p>
              <p className="text-xs text-slate-400 mt-1">
                Supports files &gt; 1 GB via exact 5 MiB offset-based streaming chunks
              </p>
            </div>
          </div>
        ) : (
          <div className="flex flex-col sm:flex-row items-center justify-between gap-4 text-left">
            <div className="flex items-center gap-3.5 min-w-0">
              <div className="w-12 h-12 rounded-xl bg-indigo-500/15 border border-indigo-500/30 flex items-center justify-center text-indigo-400 shrink-0">
                <FileArchive className="w-6 h-6" />
              </div>
              <div className="min-w-0">
                <p className="text-sm font-semibold text-white truncate">{file.name}</p>
                <p className="text-xs text-slate-400 mt-0.5">
                  {formatBytes(file.size)} &middot;{' '}
                  {Math.ceil(file.size / (5 * 1024 * 1024))} chunk
                  {Math.ceil(file.size / (5 * 1024 * 1024)) === 1 ? '' : 's'} (5 MiB max)
                </p>
              </div>
            </div>

            <div className="flex flex-col items-end gap-1 shrink-0">
              {isHashing ? (
                <span className="inline-flex items-center gap-1.5 text-xs text-indigo-300">
                  <span className="w-2 h-2 rounded-full bg-indigo-400 animate-pulse" />
                  {hashingLabel || 'Computing fingerprint…'}
                </span>
              ) : fingerprint ? (
                <span
                  className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-mono bg-slate-950 border border-slate-700 text-emerald-300"
                  title={`Identity fingerprint (${fingerprintMode}): ${fingerprint}`}
                >
                  <ShieldCheck className="w-3.5 h-3.5 shrink-0" />
                  {truncateHash(fingerprint, 10, 6)}
                  <span className="text-slate-500 font-sans ml-1">{fingerprintMode}</span>
                </span>
              ) : null}
              {!disabled && (
                <span className="text-[11px] text-slate-500">Click to choose a different file</span>
              )}
            </div>
          </div>
        )}
      </div>
    </div>
  );
}

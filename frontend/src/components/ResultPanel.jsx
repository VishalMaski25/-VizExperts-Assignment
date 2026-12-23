import React, { useState } from 'react';
import {
  CheckCircle2,
  Copy,
  Check,
  Folder,
  File,
  ShieldCheck,
  AlertTriangle,
} from 'lucide-react';
import { formatBytes } from '../services/format.js';

export default function ResultPanel({ result }) {
  const [copiedField, setCopiedField] = useState(null);

  if (!result) return null;

  const copy = async (text, field) => {
    try {
      await navigator.clipboard.writeText(text);
      setCopiedField(field);
      setTimeout(() => setCopiedField(null), 1800);
    } catch {
      // ignore
    }
  };

  const zip = result.zip_summary || {};
  const topLevel = zip.top_level_entries || [];

  return (
    <section className="rounded-2xl border border-emerald-500/30 bg-emerald-500/5 p-6 space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <div className="w-10 h-10 rounded-xl bg-emerald-500/20 border border-emerald-500/30 flex items-center justify-center text-emerald-400">
            <CheckCircle2 className="w-5 h-5" />
          </div>
          <div>
            <h2 className="text-base font-semibold text-white">
              Upload Verified &amp; Finalized
            </h2>
            <p className="text-xs text-slate-300">
              {result.filename} &middot; {formatBytes(result.total_size)}
              {result.already_finalized ? ' · (Already finalized — idempotent response)' : ''}
            </p>
          </div>
        </div>

        <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-emerald-500/15 text-emerald-300 border border-emerald-500/30">
          <ShieldCheck className="w-3.5 h-3.5" />
          ZIP Central Directory Inspected (No Extraction)
        </span>
      </div>

      {/* Hashes: clearly distinguish identity fingerprint vs final content SHA-256 */}
      <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
        <HashBox
          label="Final Content Integrity Hash (Server SHA-256)"
          description="Computed via streaming hash_file('sha256') over assembled archive"
          value={result.final_hash}
          copied={copiedField === 'final'}
          onCopy={() => copy(result.final_hash, 'final')}
        />
        <HashBox
          label={`Upload Identity Fingerprint (${result.fingerprint_mode || 'sampled-v1'})`}
          description="Used during handshake to discover and resume existing uploads"
          value={result.fingerprint}
          copied={copiedField === 'fp'}
          onCopy={() => copy(result.fingerprint, 'fp')}
        />
      </div>

      {/* ZIP Summary */}
      <div className="rounded-xl border border-slate-800 bg-slate-950/70 p-4 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 className="text-sm font-semibold text-slate-100">ZIP Contents Preview (Top-Level)</h3>
          <div className="flex flex-wrap items-center gap-3 text-xs text-slate-400">
            <span>Entries: <strong className="text-slate-200">{zip.entry_count ?? 0}</strong></span>
            <span>Uncompressed: <strong className="text-slate-200">{formatBytes(zip.total_uncompressed_bytes ?? 0)}</strong></span>
            <span>Ratio: <strong className="text-slate-200">{zip.compression_ratio ?? 1}x</strong></span>
          </div>
        </div>

        {zip.suspicious_path_count > 0 && (
          <div className="flex items-center gap-2 rounded-lg bg-amber-500/10 border border-amber-500/30 px-3 py-2 text-xs text-amber-200">
            <AlertTriangle className="w-4 h-4 shrink-0 text-amber-400" />
            <span>
              {zip.suspicious_path_count} archive entr{zip.suspicious_path_count === 1 ? 'y' : 'ies'} contained
              unsafe path metadata (sanitized for display; archive was never extracted).
            </span>
          </div>
        )}

        {topLevel.length === 0 ? (
          <p className="text-xs text-slate-500 italic">Archive contains no entries.</p>
        ) : (
          <div className="max-h-56 overflow-y-auto chunk-grid-scroll divide-y divide-slate-800/70 border border-slate-800/80 rounded-lg bg-slate-900/50">
            {topLevel.map((entry, i) => (
              <div key={`${entry.name}-${i}`} className="px-3 py-2 flex items-center gap-2.5 text-xs">
                {entry.is_directory ? (
                  <Folder className="w-4 h-4 text-amber-400 shrink-0" />
                ) : (
                  <File className="w-4 h-4 text-sky-400 shrink-0" />
                )}
                <span className="font-mono text-slate-200 truncate">{entry.name}</span>
                <span className="ml-auto text-[11px] text-slate-500">
                  {entry.is_directory ? 'folder' : 'file'}
                </span>
              </div>
            ))}
          </div>
        )}

        {zip.truncated && (
          <p className="text-[11px] text-slate-500">
            Showing first {topLevel.length} safe entries out of {zip.entry_count} total.
          </p>
        )}
      </div>
    </section>
  );
}

function HashBox({ label, description, value, copied, onCopy }) {
  return (
    <div className="rounded-xl border border-slate-800 bg-slate-950/70 p-3.5 space-y-1.5">
      <div className="flex items-center justify-between gap-2">
        <span className="text-xs font-medium text-slate-200">{label}</span>
        <button
          type="button"
          onClick={onCopy}
          className="inline-flex items-center gap-1 text-[11px] text-indigo-400 hover:text-indigo-300"
        >
          {copied ? <Check className="w-3.5 h-3.5" /> : <Copy className="w-3.5 h-3.5" />}
          {copied ? 'Copied' : 'Copy'}
        </button>
      </div>
      <div className="font-mono text-[11px] text-emerald-300 break-all bg-slate-900 rounded-lg px-2.5 py-2 border border-slate-800">
        {value || '—'}
      </div>
      <p className="text-[11px] text-slate-500">{description}</p>
    </div>
  );
}

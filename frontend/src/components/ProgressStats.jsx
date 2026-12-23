import React from 'react';
import { formatBytes, formatSpeed, formatEta } from '../services/format.js';
import { Gauge, Clock, RefreshCcw, Layers, CheckCircle2 } from 'lucide-react';

const STATUS_BADGES = {
  idle: 'bg-slate-800 text-slate-300 border-slate-700',
  hashing: 'bg-indigo-500/15 text-indigo-300 border-indigo-500/30',
  ready: 'bg-sky-500/15 text-sky-300 border-sky-500/30',
  uploading: 'bg-indigo-500/15 text-indigo-300 border-indigo-500/30',
  paused: 'bg-amber-500/15 text-amber-300 border-amber-500/30',
  finalizing: 'bg-violet-500/15 text-violet-300 border-violet-500/30',
  completed: 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30',
  error: 'bg-rose-500/15 text-rose-300 border-rose-500/30',
};

export default function ProgressStats({
  status,
  progressPercent,
  uploadedBytes,
  totalBytes,
  speedBytesPerSec,
  etaSeconds,
  retryCount,
  activeWorkers,
  succeededCount,
  totalChunks,
  failedCount,
  uploadId,
}) {
  const clamped = Math.max(0, Math.min(100, progressPercent || 0));

  return (
    <div className="rounded-2xl border border-slate-800 bg-slate-900/60 p-5 space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center gap-2.5">
          <span
            className={`px-2.5 py-0.5 rounded-full text-xs font-medium uppercase tracking-wider border ${
              STATUS_BADGES[status] || STATUS_BADGES.idle
            }`}
          >
            {status}
          </span>
          {uploadId && (
            <span className="text-xs font-mono text-slate-400" title={uploadId}>
              ID: {uploadId.slice(0, 8)}…
            </span>
          )}
        </div>
        <div className="text-right">
          <span className="text-2xl font-bold tabular-nums text-white">{clamped.toFixed(1)}%</span>
          <span className="ml-2 text-xs text-slate-400 tabular-nums">
            {formatBytes(uploadedBytes)} / {formatBytes(totalBytes)}
          </span>
        </div>
      </div>

      {/* Global progress bar */}
      <div
        className="h-3 w-full rounded-full bg-slate-800 overflow-hidden"
        role="progressbar"
        aria-valuenow={Math.round(clamped)}
        aria-valuemin={0}
        aria-valuemax={100}
      >
        <div
          className={`h-full rounded-full transition-all duration-200 ${
            status === 'completed'
              ? 'bg-emerald-500'
              : status === 'error'
                ? 'bg-rose-500'
                : status === 'paused'
                  ? 'bg-amber-500'
                  : 'bg-gradient-to-r from-indigo-500 via-violet-500 to-fuchsia-500'
          }`}
          style={{ width: `${clamped}%` }}
        />
      </div>

      {/* Live metrics grid */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 pt-1">
        <MetricCard
          icon={<Gauge className="w-4 h-4 text-indigo-400" />}
          label="Transfer Speed"
          value={status === 'uploading' ? formatSpeed(speedBytesPerSec) : '0.00 MB/s'}
        />
        <MetricCard
          icon={<Clock className="w-4 h-4 text-sky-400" />}
          label="Est. Time Remaining"
          value={status === 'uploading' ? formatEta(etaSeconds) : '—'}
        />
        <MetricCard
          icon={<Layers className="w-4 h-4 text-violet-400" />}
          label="Active Workers"
          value={`${activeWorkers} / 3`}
        />
        <MetricCard
          icon={
            failedCount > 0 ? (
              <RefreshCcw className="w-4 h-4 text-rose-400" />
            ) : (
              <CheckCircle2 className="w-4 h-4 text-emerald-400" />
            )
          }
          label="Chunks / Retries"
          value={`${succeededCount}/${totalChunks} (${retryCount} retries)`}
        />
      </div>
    </div>
  );
}

function MetricCard({ icon, label, value }) {
  return (
    <div className="rounded-xl border border-slate-800/80 bg-slate-950/60 px-3.5 py-2.5">
      <div className="flex items-center gap-1.5 text-[11px] text-slate-400 mb-1">
        {icon}
        <span>{label}</span>
      </div>
      <div className="text-sm font-semibold text-slate-100 tabular-nums">{value}</div>
    </div>
  );
}

import React from 'react';
import { Play, Pause, RotateCcw, Trash2, CheckCircle2, RefreshCw } from 'lucide-react';

export default function UploadControls({
  status,
  hasFile,
  isHashing,
  hasFailedChunks,
  canFinalize,
  onStart,
  onPause,
  onResume,
  onRetryFailed,
  onFinalize,
  onCancel,
}) {
  if (!hasFile && status === 'idle') return null;

  return (
    <div className="flex flex-wrap items-center gap-2.5">
      {(status === 'ready' || status === 'idle') && hasFile && (
        <button
          type="button"
          onClick={onStart}
          disabled={isHashing}
          className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-indigo-600 text-white hover:bg-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed shadow-lg shadow-indigo-500/20 transition"
        >
          <Play className="w-4 h-4" />
          Start Upload
        </button>
      )}

      {status === 'uploading' && (
        <button
          type="button"
          onClick={onPause}
          className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-amber-500 text-slate-950 hover:bg-amber-400 transition"
        >
          <Pause className="w-4 h-4" />
          Pause
        </button>
      )}

      {status === 'paused' && (
        <button
          type="button"
          onClick={onResume}
          className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-emerald-600 text-white hover:bg-emerald-500 transition"
        >
          <Play className="w-4 h-4" />
          Resume
        </button>
      )}

      {hasFailedChunks && status !== 'uploading' && status !== 'finalizing' && (
        <button
          type="button"
          onClick={onRetryFailed}
          className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-rose-600 text-white hover:bg-rose-500 transition"
        >
          <RotateCcw className="w-4 h-4" />
          Retry Failed Chunks
        </button>
      )}

      {canFinalize && status !== 'completed' && status !== 'finalizing' && (
        <button
          type="button"
          onClick={onFinalize}
          className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-violet-600 text-white hover:bg-violet-500 transition"
        >
          <CheckCircle2 className="w-4 h-4" />
          Finalize &amp; Inspect ZIP
        </button>
      )}

      {status === 'finalizing' && (
        <span className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-violet-500/15 text-violet-200 border border-violet-500/30">
          <RefreshCw className="w-4 h-4 animate-spin" />
          Verifying SHA-256 &amp; inspecting ZIP…
        </span>
      )}

      {(status === 'uploading' ||
        status === 'paused' ||
        status === 'ready' ||
        status === 'error' ||
        status === 'completed') && (
        <button
          type="button"
          onClick={onCancel}
          className="inline-flex items-center gap-2 px-4 py-2 rounded-xl text-sm font-medium bg-slate-800 text-slate-200 hover:bg-rose-600/20 hover:text-rose-300 hover:border-rose-500/40 border border-slate-700 transition ml-auto"
        >
          <Trash2 className="w-4 h-4" />
          {status === 'completed' ? 'Upload Another' : 'Cancel & Delete'}
        </button>
      )}
    </div>
  );
}

import React, { useState } from 'react';
import { FileArchive, KeyRound, CheckCircle2, AlertTriangle, RefreshCw } from 'lucide-react';

export default function Header({ health, healthLoading, onRefreshHealth, apiKey, onApiKeyChange }) {
  const [showAuth, setShowAuth] = useState(false);

  const dbOk = health?.checks?.database;
  const storageOk = health?.checks?.storage_writable;
  const zipOk = health?.checks?.zip_extension;
  const allOk = health?.status === 'ok';

  return (
    <header className="border-b border-slate-800/80 bg-slate-950/80 backdrop-blur-md sticky top-0 z-20">
      <div className="max-w-6xl mx-auto px-4 sm:px-6 py-4 flex flex-wrap items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <div className="w-10 h-10 rounded-xl bg-gradient-to-br from-indigo-500 to-violet-600 flex items-center justify-center shadow-lg shadow-indigo-500/20">
            <FileArchive className="w-5 h-5 text-white" />
          </div>
          <div>
            <h1 className="text-lg font-semibold tracking-tight text-white">
              Large ZIP Chunk Uploader
            </h1>
            <p className="text-xs text-slate-400">
              5 MiB chunking &middot; 3x concurrent queue &middot; SHA-256 verified &middot; Resumable
            </p>
          </div>
        </div>

        <div className="flex items-center gap-2">
          {health?.config?.failure_simulation_rate > 0 && (
            <span className="px-2.5 py-1 rounded-full text-xs font-medium bg-amber-500/10 text-amber-300 border border-amber-500/30">
              Dev Fail Sim: {Math.round(health.config.failure_simulation_rate * 100)}%
            </span>
          )}

          <button
            type="button"
            onClick={onRefreshHealth}
            className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-medium border transition ${
              allOk
                ? 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30 hover:bg-emerald-500/20'
                : 'bg-rose-500/10 text-rose-300 border-rose-500/30 hover:bg-rose-500/20'
            }`}
            title={`DB: ${dbOk ? 'OK' : 'DOWN'} | Storage: ${storageOk ? 'OK' : 'DOWN'} | ZipArchive: ${zipOk ? 'OK' : 'DOWN'}`}
          >
            {healthLoading ? (
              <RefreshCw className="w-3.5 h-3.5 animate-spin" />
            ) : allOk ? (
              <CheckCircle2 className="w-3.5 h-3.5" />
            ) : (
              <AlertTriangle className="w-3.5 h-3.5" />
            )}
            <span>{allOk ? 'Backend Ready' : health ? 'Degraded' : 'Offline'}</span>
          </button>

          {health?.config?.auth_enabled && (
            <button
              type="button"
              onClick={() => setShowAuth((s) => !s)}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium bg-slate-800 text-slate-200 border border-slate-700 hover:bg-slate-700 transition"
            >
              <KeyRound className="w-3.5 h-3.5" />
              API Key
            </button>
          )}
        </div>
      </div>

      {showAuth && (
        <div className="border-t border-slate-800 bg-slate-900/90 px-4 sm:px-6 py-3">
          <div className="max-w-6xl mx-auto flex flex-wrap items-center gap-3">
            <label htmlFor="api-key-input" className="text-xs text-slate-300 font-medium">
              X-API-Key Header:
            </label>
            <input
              id="api-key-input"
              type="password"
              value={apiKey}
              onChange={(e) => onApiKeyChange(e.target.value)}
              placeholder="Enter backend API_KEY"
              className="flex-1 min-w-[220px] max-w-sm px-3 py-1.5 text-xs rounded-lg bg-slate-950 border border-slate-700 text-slate-100 focus:outline-none focus:ring-2 focus:ring-indigo-500"
            />
            <span className="text-[11px] text-slate-400">Stored in memory for this tab only.</span>
          </div>
        </div>
      )}
    </header>
  );
}

import React, { useMemo } from 'react';

const STATE_STYLES = {
  pending: 'bg-slate-800 border-slate-700 text-slate-400',
  uploading: 'bg-indigo-500 border-indigo-400 text-white animate-pulse',
  success: 'bg-emerald-500/85 border-emerald-400 text-emerald-950',
  error: 'bg-rose-500/85 border-rose-400 text-white',
};

export default function ChunkGrid({ chunkStates, totalChunks }) {
  const counts = useMemo(() => {
    const c = { pending: 0, uploading: 0, success: 0, error: 0 };
    for (let i = 0; i < totalChunks; i++) {
      const st = chunkStates[i]?.state || 'pending';
      c[st] = (c[st] || 0) + 1;
    }
    return c;
  }, [chunkStates, totalChunks]);

  if (totalChunks <= 0) return null;

  return (
    <div className="rounded-2xl border border-slate-800 bg-slate-900/60 p-5 space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-slate-100">
          Chunk Status Grid <span className="text-slate-400 font-normal">({totalChunks} total)</span>
        </h2>

        {/* Legend */}
        <div className="flex flex-wrap items-center gap-3 text-xs text-slate-300">
          <LegendDot color="bg-slate-700 border-slate-600" label={`Pending (${counts.pending})`} />
          <LegendDot color="bg-indigo-500 border-indigo-400" label={`Uploading (${counts.uploading})`} />
          <LegendDot color="bg-emerald-500 border-emerald-400" label={`Success (${counts.success})`} />
          <LegendDot color="bg-rose-500 border-rose-400" label={`Error (${counts.error})`} />
        </div>
      </div>

      <div
        className="chunk-grid-scroll max-h-60 overflow-y-auto rounded-xl bg-slate-950/70 border border-slate-800/80 p-3"
        aria-label="Per-chunk upload status grid"
      >
        <div
          className="grid gap-1.5"
          style={{
            gridTemplateColumns:
              totalChunks > 200
                ? 'repeat(auto-fill, minmax(14px, 1fr))'
                : 'repeat(auto-fill, minmax(30px, 1fr))',
          }}
        >
          {Array.from({ length: totalChunks }, (_, idx) => {
            const info = chunkStates[idx] || { state: 'pending', attempt: 0, error: null };
            const cls = STATE_STYLES[info.state] || STATE_STYLES.pending;
            const title =
              `Chunk #${idx} — ${info.state.toUpperCase()}` +
              (info.attempt ? ` (attempt ${info.attempt + 1})` : '') +
              (info.error?.message ? `\n${info.error.message}` : '');

            return (
              <div
                key={idx}
                title={title}
                aria-label={title}
                className={`chunk-cell-transition rounded border flex items-center justify-center font-mono select-none ${
                  totalChunks > 200 ? 'h-3.5 text-[0px]' : 'h-7 text-[10px] font-medium'
                } ${cls}`}
              >
                {totalChunks <= 200 ? idx : ''}
              </div>
            );
          })}
        </div>
      </div>
    </div>
  );
}

function LegendDot({ color, label }) {
  return (
    <span className="inline-flex items-center gap-1.5">
      <span className={`w-2.5 h-2.5 rounded-sm border ${color}`} />
      <span>{label}</span>
    </span>
  );
}

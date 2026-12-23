import React, { useCallback, useEffect, useRef, useState } from 'react';
import Header from './components/Header.jsx';
import DropZone from './components/DropZone.jsx';
import UploadControls from './components/UploadControls.jsx';
import ProgressStats from './components/ProgressStats.jsx';
import ChunkGrid from './components/ChunkGrid.jsx';
import ResultPanel from './components/ResultPanel.jsx';
import ErrorBanner from './components/ErrorBanner.jsx';
import {
  checkHealth,
  handshakeUpload,
  uploadChunk,
  finalizeUpload,
  deleteUpload,
  getUploadStatus,
  extractApiError,
  setApiKey as setClientApiKey,
} from './services/api.js';
import { computeFileFingerprint, sha256Blob } from './services/fingerprint.js';
import {
  saveUploadSession,
  loadUploadSession,
  clearUploadSession,
} from './services/persistence.js';
import {
  ChunkUploadQueue,
  DEFAULT_CHUNK_SIZE,
  DEFAULT_CONCURRENCY,
  DEFAULT_MAX_RETRIES,
  sliceChunk,
} from './services/chunkQueue.js';

export default function App() {
  const [health, setHealth] = useState(null);
  const [healthLoading, setHealthLoading] = useState(false);
  const [apiKey, setApiKey] = useState('');

  const [savedSession, setSavedSession] = useState(null);
  const [file, setFile] = useState(null);
  const [fingerprint, setFingerprint] = useState(null);
  const [fingerprintMode, setFingerprintMode] = useState('sampled-v1');
  const [isHashing, setIsHashing] = useState(false);
  const [hashingLabel, setHashingLabel] = useState('');

  const [uploadId, setUploadId] = useState(null);
  const [status, setStatus] = useState('idle'); // idle | hashing | ready | uploading | paused | finalizing | completed | error
  const [totalChunks, setTotalChunks] = useState(0);
  const [chunkStates, setChunkStates] = useState({});
  const [retryCount, setRetryCount] = useState(0);
  const [activeWorkers, setActiveWorkers] = useState(0);
  const [speedBytesPerSec, setSpeedBytesPerSec] = useState(0);
  const [etaSeconds, setEtaSeconds] = useState(0);
  const [uploadedBytes, setUploadedBytes] = useState(0);
  const [result, setResult] = useState(null);
  const [errorBanner, setErrorBanner] = useState(null);
  const [eventLog, setEventLog] = useState([]);

  const queueRef = useRef(null);
  const sessionRef = useRef(null);
  const fileRef = useRef(null);
  const inFlightBytesRef = useRef(new Map());
  const committedChunksRef = useRef(new Map()); // chunkIndex -> byte size (deduplicated)
  const speedSamplesRef = useRef([]);

  const getCommittedBytes = useCallback(() => {
    let sum = 0;
    for (const sz of committedChunksRef.current.values()) {
      sum += sz;
    }
    return sum;
  }, []);

  const logEvent = useCallback((msg, level = 'info') => {
    setEventLog((prev) => [
      { id: `${Date.now()}-${Math.random()}`, ts: new Date().toLocaleTimeString(), msg, level },
      ...prev.slice(0, 29),
    ]);
  }, []);

  const refreshHealth = useCallback(async () => {
    setHealthLoading(true);
    try {
      const data = await checkHealth();
      setHealth(data);
    } catch {
      setHealth(null);
    } finally {
      setHealthLoading(false);
    }
  }, []);

  useEffect(() => {
    refreshHealth();
    const persisted = loadUploadSession();
    if (persisted && persisted.status !== 'COMPLETED') {
      setSavedSession(persisted);
      // Verify server still knows this session
      getUploadStatus(persisted.upload_id)
        .then((remote) => {
          if (remote.status === 'COMPLETED') {
            clearUploadSession();
            setSavedSession(null);
            setResult(remote);
            setStatus('completed');
            setUploadId(remote.upload_id);
            setTotalChunks(remote.total_chunks);
            setUploadedBytes(remote.total_size);
          } else {
            const merged = { ...persisted, ...remote };
            setSavedSession(merged);
            saveUploadSession(merged);
          }
        })
        .catch((err) => {
          const apiErr = extractApiError(err);
          if (apiErr.status === 404) {
            // Session expired/cleaned up on backend; clear stale local pointer
            clearUploadSession();
            setSavedSession(null);
            logEvent('Previous upload session expired on server and was cleared.', 'warn');
          }
          // Otherwise server may be temporarily offline; keep local notice so user can reselect
        });
    }
  }, [refreshHealth, logEvent]);

  const handleApiKeyChange = (val) => {
    setApiKey(val);
    setClientApiKey(val);
  };

  const recalcBytesAndSpeed = useCallback((totalFileSize) => {
    let inFlight = 0;
    for (const v of inFlightBytesRef.current.values()) {
      inFlight += v;
    }
    const totalNow = Math.min(totalFileSize, getCommittedBytes() + inFlight);
    setUploadedBytes(totalNow);

    const now = performance.now();
    speedSamplesRef.current.push({ t: now, b: totalNow });
    // Keep 5-second rolling window
    const cutoff = now - 5000;
    while (speedSamplesRef.current.length > 2 && speedSamplesRef.current[0].t < cutoff) {
      speedSamplesRef.current.shift();
    }
    if (speedSamplesRef.current.length >= 2) {
      const first = speedSamplesRef.current[0];
      const last = speedSamplesRef.current[speedSamplesRef.current.length - 1];
      const dtSec = (last.t - first.t) / 1000;
      if (dtSec > 0.2) {
        const bps = Math.max(0, (last.b - first.b) / dtSec);
        setSpeedBytesPerSec(bps);
        const remaining = Math.max(0, totalFileSize - totalNow);
        setEtaSeconds(bps > 0 ? remaining / bps : 0);
      }
    }
  }, []);

  const resetState = useCallback(() => {
    if (queueRef.current) {
      queueRef.current.cancel();
      queueRef.current = null;
    }
    fileRef.current = null;
    sessionRef.current = null;
    inFlightBytesRef.current.clear();
    committedChunksRef.current.clear();
    speedSamplesRef.current = [];
    setFile(null);
    setFingerprint(null);
    setUploadId(null);
    setTotalChunks(0);
    setChunkStates({});
    setRetryCount(0);
    setActiveWorkers(0);
    setSpeedBytesPerSec(0);
    setEtaSeconds(0);
    setUploadedBytes(0);
    setResult(null);
    setErrorBanner(null);
    setStatus('idle');
  }, []);

  const handleFileSelected = async (selectedFile) => {
    setErrorBanner(null);
    setResult(null);

    if (!selectedFile.name.toLowerCase().endsWith('.zip')) {
      setErrorBanner({
        message: 'Invalid file type selected.',
        details: 'Only .zip archives are accepted.',
      });
      return;
    }

    if (queueRef.current) {
      queueRef.current.cancel();
      queueRef.current = null;
    }

    setFile(selectedFile);
    fileRef.current = selectedFile;
    setIsHashing(true);
    setStatus('hashing');
    setFingerprint(null);
    setChunkStates({});
    setRetryCount(0);
    setUploadedBytes(0);
    setSpeedBytesPerSec(0);
    setEtaSeconds(0);

    try {
      const fpResult = await computeFileFingerprint(selectedFile, (_, label) => {
        setHashingLabel(label);
      });
      setFingerprint(fpResult.fingerprint);
      setFingerprintMode(fpResult.mode);

      // If recovering a saved session after refresh, verify fingerprint matches
      if (savedSession) {
        if (
          savedSession.fingerprint !== fpResult.fingerprint ||
          savedSession.total_size !== selectedFile.size
        ) {
          setErrorBanner({
            message: 'Selected file does not match the saved upload session.',
            details: `Expected fingerprint ${savedSession.fingerprint.slice(0, 12)}…, got ${fpResult.fingerprint.slice(0, 12)}…. Starting a fresh handshake for the newly selected file.`,
          });
          logEvent('Fingerprint mismatch against saved session; performing fresh handshake.', 'warn');
        } else {
          logEvent('Reselected file fingerprint verified against saved session!', 'success');
        }
      }

      // Discover existing upload or initialize a new one
      const handshake = await handshakeUpload({
        filename: selectedFile.name,
        total_size: selectedFile.size,
        fingerprint: fpResult.fingerprint,
        fingerprint_mode: fpResult.mode,
        mime_type: selectedFile.type || 'application/zip',
      });

      sessionRef.current = handshake;
      setUploadId(handshake.upload_id);
      setTotalChunks(handshake.total_chunks);

      const initialStates = {};
      for (let i = 0; i < handshake.total_chunks; i++) {
        initialStates[i] = { state: 'pending', attempt: 0, error: null };
      }
      committedChunksRef.current.clear();
      const chunkSize = handshake.chunk_size || DEFAULT_CHUNK_SIZE;
      for (const idx of handshake.uploaded_chunks || []) {
        initialStates[idx] = { state: 'success', attempt: 0, error: null };
        const start = idx * chunkSize;
        const size = Math.max(0, Math.min(handshake.total_size, start + chunkSize) - start);
        committedChunksRef.current.set(idx, size);
      }
      setChunkStates(initialStates);
      setUploadedBytes(getCommittedBytes());
      inFlightBytesRef.current.clear();

      if (handshake.status === 'COMPLETED') {
        clearUploadSession();
        setSavedSession(null);
        setResult(handshake);
        setStatus('completed');
        setUploadedBytes(handshake.total_size);
        logEvent('File already uploaded & verified on server (deduplicated via fingerprint).', 'success');
      } else {
        saveUploadSession(handshake);
        setSavedSession(null);
        setStatus('ready');
        if (handshake.resumed) {
          logEvent(
            `Resumed existing upload ${handshake.upload_id.slice(0, 8)}… (${handshake.uploaded_chunks.length}/${handshake.total_chunks} chunks already stored).`,
            'success'
          );
        } else {
          logEvent(
            `Initialized upload ${handshake.upload_id.slice(0, 8)}… (${handshake.total_chunks} chunks of 5 MiB max).`
          );
        }
      }
    } catch (err) {
      const apiErr = extractApiError(err);
      setErrorBanner({ message: apiErr.message, details: apiErr.code });
      setStatus('error');
      logEvent(`Handshake failed: ${apiErr.message}`, 'error');
    } finally {
      setIsHashing(false);
      setHashingLabel('');
    }
  };

  const runFinalize = useCallback(
    async (idToFinalize) => {
      setStatus('finalizing');
      setSpeedBytesPerSec(0);
      setEtaSeconds(0);
      logEvent('All chunks uploaded. Requesting atomic finalization, SHA-256 & ZIP inspection…');

      try {
        const expectedFullHash =
          sessionRef.current?.fingerprint_mode === 'full-sha256'
            ? sessionRef.current.fingerprint
            : null;
        const fin = await finalizeUpload(idToFinalize, expectedFullHash);
        clearUploadSession();
        setResult(fin);
        setStatus('completed');
        setUploadedBytes(fin.total_size);
        logEvent(`Upload finalized! SHA-256: ${fin.final_hash.slice(0, 16)}…`, 'success');
      } catch (err) {
        const apiErr = extractApiError(err);
        setErrorBanner({
          message: `Finalization failed: ${apiErr.message}`,
          details: apiErr.code,
        });
        setStatus('error');
        logEvent(`Finalization failed: ${apiErr.message}`, 'error');
      }
    },
    [logEvent]
  );

  const attachQueueCompletion = useCallback(
    (promise, sessionId) => {
      if (!promise || typeof promise.then !== 'function') return;
      promise.then((summary) => {
        if (summary.cancelled) return;
        if (summary.failed.length > 0) {
          setStatus('error');
          setSpeedBytesPerSec(0);
          setEtaSeconds(0);
          setErrorBanner({
            message: `${summary.failed.length} chunk${summary.failed.length === 1 ? '' : 's'} failed after retries.`,
            details: 'Use "Retry Failed Chunks" to re-attempt remaining chunks.',
          });
          logEvent(`${summary.failed.length} chunk(s) failed permanently or exhausted retries.`, 'error');
          return;
        }
        if (!summary.paused && summary.failed.length === 0) {
          runFinalize(sessionId);
        }
      });
    },
    [logEvent, runFinalize]
  );

  const launchQueue = useCallback(
    (missingIndexes) => {
      const activeFile = fileRef.current;
      const session = sessionRef.current;
      if (!activeFile || !session) return;

      if (missingIndexes.length === 0) {
        runFinalize(session.upload_id);
        return;
      }

      setErrorBanner(null);
      setStatus('uploading');
      speedSamplesRef.current = [{ t: performance.now(), b: getCommittedBytes() }];

      const queue = new ChunkUploadQueue({
        chunkIndexes: missingIndexes,
        concurrency: DEFAULT_CONCURRENCY,
        maxRetries: DEFAULT_MAX_RETRIES,
        onActiveCountChange: (count) => setActiveWorkers(count),
        onRetry: (idx, attempt, delayMs, err) => {
          setRetryCount((c) => c + 1);
          logEvent(
            `Chunk #${idx} transient error (${err?.message || 'failed'}). Retry ${attempt}/${DEFAULT_MAX_RETRIES} in ${Math.round(delayMs)}ms…`,
            'warn'
          );
        },
        onChunkState: (idx, state, meta = {}) => {
          setChunkStates((prev) => ({
            ...prev,
            [idx]: {
              state,
              attempt: meta.attempt ?? prev[idx]?.attempt ?? 0,
              error: meta.error ?? null,
            },
          }));
          if (state === 'error' || state === 'pending') {
            inFlightBytesRef.current.delete(idx);
            recalcBytesAndSpeed(activeFile.size);
          }
        },
        uploadFn: async (idx, signal) => {
          const chunkSize = session.chunk_size || DEFAULT_CHUNK_SIZE;
          const blob = sliceChunk(activeFile, idx, chunkSize);
          const checksum = await sha256Blob(blob);

          try {
            await uploadChunk({
              uploadId: session.upload_id,
              chunkIndex: idx,
              chunkBlob: blob,
              checksum,
              signal,
              onUploadProgress: (evt) => {
                if (evt.loaded != null) {
                  inFlightBytesRef.current.set(idx, Math.min(blob.size, evt.loaded));
                  recalcBytesAndSpeed(activeFile.size);
                }
              },
            });
          } catch (rawErr) {
            throw extractApiError(rawErr);
          }

          inFlightBytesRef.current.delete(idx);
          committedChunksRef.current.set(idx, blob.size);
          // Keep localStorage snapshot updated as chunks commit
          saveUploadSession({
            ...session,
            uploaded_chunks: [...committedChunksRef.current.keys()].sort((a, b) => a - b),
          });
          recalcBytesAndSpeed(activeFile.size);
        },
      });

      queueRef.current = queue;
      attachQueueCompletion(queue.start(), session.upload_id);
    },
    [attachQueueCompletion, getCommittedBytes, logEvent, recalcBytesAndSpeed, runFinalize]
  );

  const handleStart = () => {
    const session = sessionRef.current;
    if (!session) return;
    const missing = [];
    for (let i = 0; i < session.total_chunks; i++) {
      if (chunkStates[i]?.state !== 'success') {
        missing.push(i);
      }
    }
    launchQueue(missing);
  };

  const handlePause = () => {
    if (queueRef.current) {
      queueRef.current.pause();
    }
    inFlightBytesRef.current.clear();
    setUploadedBytes(getCommittedBytes());
    setStatus('paused');
    setSpeedBytesPerSec(0);
    setEtaSeconds(0);
    logEvent('Upload paused by user.');
  };

  const handleResume = () => {
    if (queueRef.current) {
      setStatus('uploading');
      speedSamplesRef.current = [{ t: performance.now(), b: getCommittedBytes() }];
      queueRef.current.resume();
      logEvent('Resuming upload queue…');
    } else {
      handleStart();
    }
  };

  const handleRetryFailed = () => {
    const session = sessionRef.current;
    if (queueRef.current && session) {
      setErrorBanner(null);
      setStatus('uploading');
      speedSamplesRef.current = [{ t: performance.now(), b: getCommittedBytes() }];
      const nextPromise = queueRef.current.retryFailed();
      attachQueueCompletion(nextPromise, session.upload_id);
      logEvent('Retrying failed chunks…');
    } else {
      handleStart();
    }
  };

  const handleCancel = async () => {
    const currentId = uploadId;
    if (queueRef.current) {
      queueRef.current.cancel();
      queueRef.current = null;
    }

    if (currentId && status !== 'completed') {
      try {
        await deleteUpload(currentId);
        logEvent(`Cancelled and deleted upload ${currentId.slice(0, 8)}…`);
      } catch (err) {
        const apiErr = extractApiError(err);
        if (apiErr.status !== 404) {
          logEvent(`Server cleanup warning: ${apiErr.message}`, 'warn');
        }
      }
    }

    clearUploadSession();
    setSavedSession(null);
    resetState();
  };

  const handleDiscardSaved = async () => {
    if (savedSession?.upload_id) {
      try {
        await deleteUpload(savedSession.upload_id);
      } catch {
        // Ignore if already removed
      }
    }
    clearUploadSession();
    setSavedSession(null);
  };

  const succeededCount = Object.values(chunkStates).filter((c) => c.state === 'success').length;
  const failedCount = Object.values(chunkStates).filter((c) => c.state === 'error').length;
  const progressPercent =
    file && file.size > 0
      ? status === 'completed'
        ? 100
        : (uploadedBytes / file.size) * 100
      : 0;
  const canFinalize = totalChunks > 0 && succeededCount === totalChunks;

  return (
    <div className="min-h-screen flex flex-col bg-slate-950 text-slate-100">
      <Header
        health={health}
        healthLoading={healthLoading}
        onRefreshHealth={refreshHealth}
        apiKey={apiKey}
        onApiKeyChange={handleApiKeyChange}
      />

      <main className="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 py-8 space-y-6">
        <ErrorBanner
          message={errorBanner?.message}
          details={errorBanner?.details}
          onDismiss={() => setErrorBanner(null)}
        />

        <DropZone
          file={file}
          fingerprint={fingerprint}
          fingerprintMode={fingerprintMode}
          isHashing={isHashing}
          hashingLabel={hashingLabel}
          savedSession={savedSession}
          disabled={status === 'uploading' || status === 'finalizing'}
          onFileSelected={handleFileSelected}
          onDiscardSaved={handleDiscardSaved}
        />

        <UploadControls
          status={status}
          hasFile={Boolean(file)}
          isHashing={isHashing}
          hasFailedChunks={failedCount > 0}
          canFinalize={canFinalize}
          onStart={handleStart}
          onPause={handlePause}
          onResume={handleResume}
          onRetryFailed={handleRetryFailed}
          onFinalize={() => uploadId && runFinalize(uploadId)}
          onCancel={handleCancel}
        />

        {file && totalChunks > 0 && (
          <>
            <ProgressStats
              status={status}
              progressPercent={progressPercent}
              uploadedBytes={uploadedBytes}
              totalBytes={file.size}
              speedBytesPerSec={speedBytesPerSec}
              etaSeconds={etaSeconds}
              retryCount={retryCount}
              activeWorkers={activeWorkers}
              succeededCount={succeededCount}
              totalChunks={totalChunks}
              failedCount={failedCount}
              uploadId={uploadId}
            />

            <ChunkGrid chunkStates={chunkStates} totalChunks={totalChunks} />
          </>
        )}

        <ResultPanel result={result} />

        {eventLog.length > 0 && (
          <section className="rounded-2xl border border-slate-800/80 bg-slate-900/40 p-4">
            <h3 className="text-xs font-semibold uppercase tracking-wider text-slate-400 mb-2">
              Activity Log
            </h3>
            <ul className="space-y-1 max-h-40 overflow-y-auto chunk-grid-scroll font-mono text-[11px]">
              {eventLog.map((item) => (
                <li
                  key={item.id}
                  className={
                    item.level === 'error'
                      ? 'text-rose-300'
                      : item.level === 'warn'
                        ? 'text-amber-300'
                        : item.level === 'success'
                          ? 'text-emerald-300'
                          : 'text-slate-400'
                  }
                >
                  <span className="text-slate-600 mr-2">[{item.ts}]</span>
                  {item.msg}
                </li>
              ))}
            </ul>
          </section>
        )}
      </main>

      <footer className="border-t border-slate-900 py-4 text-center text-[11px] text-slate-500">
        PHP 8.2+ Streaming I/O &middot; MySQL 8 InnoDB &middot; ZipArchive Central Directory Peek &middot; Docker Compose
      </footer>
    </div>
  );
}

/**
 * Pure JavaScript chunk slicing, retry/backoff, and bounded-concurrency queue.
 * Zero React dependencies so it can be directly tested in Node.js (`node --test`).
 */

export const DEFAULT_CHUNK_SIZE = 5 * 1024 * 1024; // Exact 5 MiB
export const DEFAULT_CONCURRENCY = 3;
export const DEFAULT_MAX_RETRIES = 3; // Max 3 retries after initial attempt
export const BASE_BACKOFF_MS = 1000;  // 1s, 2s, 4s exponential backoff

/**
 * Slices a file/blob descriptor into exact chunk byte ranges.
 */
export function buildChunkPlan(totalSize, chunkSize = DEFAULT_CHUNK_SIZE) {
  if (!Number.isFinite(totalSize) || totalSize <= 0) {
    throw new RangeError('totalSize must be a positive number');
  }
  if (!Number.isFinite(chunkSize) || chunkSize <= 0) {
    throw new RangeError('chunkSize must be a positive number');
  }

  const totalChunks = Math.ceil(totalSize / chunkSize);
  const chunks = [];
  for (let i = 0; i < totalChunks; i++) {
    const start = i * chunkSize;
    const end = Math.min(totalSize, start + chunkSize);
    chunks.push({
      index: i,
      start,
      end,
      size: end - start,
    });
  }
  return chunks;
}

/**
 * Slices a single chunk Blob using Blob.prototype.slice().
 */
export function sliceChunk(file, chunkIndex, chunkSize = DEFAULT_CHUNK_SIZE) {
  const start = chunkIndex * chunkSize;
  const end = Math.min(file.size, start + chunkSize);
  return file.slice(start, end);
}

/**
 * Determines if an error is transient and eligible for automatic retry.
 * Retries network errors (no HTTP status) and HTTP 5xx (and 408/429 timeouts/rate limits).
 * Never retries permanent 4xx errors (400, 401, 403, 404, 409, 413, 422, etc.).
 */
export function isRetryableError(error) {
  if (!error) return false;
  if (error.isCancelled || error.code === 'CANCELLED' || error.name === 'AbortError' || error.name === 'CanceledError') {
    return false;
  }
  const status = error.status ?? error.response?.status ?? 0;
  if (status === 0) {
    return true; // Transient network error / timeout / disconnect
  }
  if (status >= 500 && status <= 599) {
    return true; // Server error
  }
  return false; // Permanent 4xx error — do NOT retry
}

/**
 * Exponential backoff delay for retryAttempt in [1, 2, 3]:
 * - retry 1: 1000ms + jitter [0..250ms]
 * - retry 2: 2000ms + jitter [0..250ms]
 * - retry 3: 4000ms + jitter [0..250ms]
 */
export function computeBackoffMs(retryAttempt, { baseMs = BASE_BACKOFF_MS, randomFn = Math.random, maxJitterMs = 250 } = {}) {
  const exp = Math.max(0, retryAttempt - 1);
  const baseDelay = baseMs * Math.pow(2, exp);
  const jitter = Math.floor(randomFn() * maxJitterMs);
  return baseDelay + jitter;
}

function abortableSleep(ms, signal) {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) {
      const err = new Error('Aborted');
      err.name = 'AbortError';
      err.isCancelled = true;
      reject(err);
      return;
    }
    const timer = setTimeout(() => {
      if (signal) signal.removeEventListener('abort', onAbort);
      resolve();
    }, ms);
    const onAbort = () => {
      clearTimeout(timer);
      const err = new Error('Aborted');
      err.name = 'AbortError';
      err.isCancelled = true;
      reject(err);
    };
    if (signal) {
      signal.addEventListener('abort', onAbort, { once: true });
    }
  });
}

/**
 * Bounded concurrency queue for uploading chunks with pause/resume/cancel and retry/backoff.
 */
export class ChunkUploadQueue {
  constructor({
    chunkIndexes,
    concurrency = DEFAULT_CONCURRENCY,
    maxRetries = DEFAULT_MAX_RETRIES,
    baseBackoffMs = BASE_BACKOFF_MS,
    maxJitterMs = 250,
    randomFn = Math.random,
    sleepFn = abortableSleep,
    uploadFn,
    onChunkState = () => {},
    onRetry = () => {},
    onActiveCountChange = () => {},
  }) {
    if (typeof uploadFn !== 'function') {
      throw new TypeError('uploadFn must be a function');
    }
    this.pending = [...chunkIndexes];
    this.concurrency = Math.max(1, concurrency);
    this.maxRetries = Math.max(0, maxRetries);
    this.baseBackoffMs = baseBackoffMs;
    this.maxJitterMs = maxJitterMs;
    this.randomFn = randomFn;
    this.sleepFn = sleepFn;
    this.uploadFn = uploadFn;
    this.onChunkState = onChunkState;
    this.onRetry = onRetry;
    this.onActiveCountChange = onActiveCountChange;

    this.activeCount = 0;
    this.paused = false;
    this.cancelled = false;
    this.succeeded = new Set();
    this.failed = new Map(); // index -> error
    this.activeControllers = new Map(); // index -> AbortController
    this._doneResolve = null;
    this._running = false;
  }

  start() {
    if (this._running) {
      return this._promise;
    }
    this._running = true;
    this.paused = false;
    this.cancelled = false;

    this._promise = new Promise((resolve) => {
      this._doneResolve = resolve;
      this._pump();
    });
    return this._promise;
  }

  pause() {
    this.paused = true;
    for (const controller of this.activeControllers.values()) {
      controller.abort();
    }
  }

  resume(extraChunkIndexes = []) {
    if (this.cancelled) return;
    if (extraChunkIndexes.length > 0) {
      const seen = new Set(this.pending);
      for (const idx of extraChunkIndexes) {
        if (!this.succeeded.has(idx) && !seen.has(idx)) {
          this.failed.delete(idx);
          this.pending.push(idx);
          seen.add(idx);
          this.onChunkState(idx, 'pending', { error: null });
        }
      }
    }
    this.paused = false;
    this._pump();
  }

  cancel() {
    this.cancelled = true;
    this.paused = true;
    this.pending = [];
    for (const controller of this.activeControllers.values()) {
      controller.abort();
    }
    this._checkFinished();
  }

  retryFailed() {
    if (this.failed.size === 0) return;
    const toRetry = [...this.failed.keys()].sort((a, b) => a - b);
    this.failed.clear();
    for (const idx of toRetry) {
      this.pending.push(idx);
      this.onChunkState(idx, 'pending', { error: null });
    }
    this.paused = false;
    if (!this._running) {
      return this.start();
    }
    this._pump();
    return this._promise;
  }

  _pump() {
    if (this.cancelled || this.paused) {
      this._checkFinished();
      return;
    }

    while (!this.paused && !this.cancelled && this.activeCount < this.concurrency && this.pending.length > 0) {
      const chunkIndex = this.pending.shift();
      this._runChunk(chunkIndex);
    }

    this._checkFinished();
  }

  _requeueFront(chunkIndex) {
    if (this.cancelled || this.succeeded.has(chunkIndex)) return;
    if (!this.pending.includes(chunkIndex)) {
      this.pending.unshift(chunkIndex);
    }
    this.onChunkState(chunkIndex, 'pending', { error: null });
  }

  async _runChunk(chunkIndex) {
    this.activeCount += 1;
    this.onActiveCountChange(this.activeCount);

    const controller = new AbortController();
    this.activeControllers.set(chunkIndex, controller);

    try {
      let attempt = 0;
      while (true) {
        if (this.cancelled || this.paused || controller.signal.aborted) {
          this._requeueFront(chunkIndex);
          return;
        }

        this.onChunkState(chunkIndex, 'uploading', { attempt });

        try {
          await this.uploadFn(chunkIndex, controller.signal, attempt);
          this.succeeded.add(chunkIndex);
          this.failed.delete(chunkIndex);
          this.onChunkState(chunkIndex, 'success', { attempt, error: null });
          return;
        } catch (err) {
          if (this.cancelled || this.paused || controller.signal.aborted || err?.isCancelled) {
            this._requeueFront(chunkIndex);
            return;
          }

          if (!isRetryableError(err) || attempt >= this.maxRetries) {
            this.failed.set(chunkIndex, err);
            this.onChunkState(chunkIndex, 'error', { attempt, error: err });
            return;
          }

          attempt += 1;
          const delayMs = computeBackoffMs(attempt, {
            baseMs: this.baseBackoffMs,
            randomFn: this.randomFn,
            maxJitterMs: this.maxJitterMs,
          });
          this.onRetry(chunkIndex, attempt, delayMs, err);
          this.onChunkState(chunkIndex, 'uploading', { attempt, retryDelayMs: delayMs, error: err });

          try {
            await this.sleepFn(delayMs, controller.signal);
          } catch {
            this._requeueFront(chunkIndex);
            return;
          }
        }
      }
    } finally {
      this.activeControllers.delete(chunkIndex);
      this.activeCount -= 1;
      this.onActiveCountChange(this.activeCount);
      this._pump();
    }
  }

  _checkFinished() {
    if (!this._running || !this._doneResolve) return;
    if (this.activeCount === 0 && (this.cancelled || this.paused || this.pending.length === 0)) {
      if (this.paused && !this.cancelled && this.pending.length > 0) {
        // Keep queue alive while paused so resume() can continue seamlessly
        return;
      }
      const resolve = this._doneResolve;
      this._doneResolve = null;
      this._running = false;
      resolve({
        succeeded: [...this.succeeded].sort((a, b) => a - b),
        failed: [...this.failed.entries()].map(([index, error]) => ({ index, error })),
        cancelled: this.cancelled,
        paused: this.paused,
      });
    }
  }
}

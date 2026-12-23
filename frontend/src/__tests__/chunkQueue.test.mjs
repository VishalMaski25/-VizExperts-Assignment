import test from 'node:test';
import assert from 'node:assert/strict';
import {
  DEFAULT_CHUNK_SIZE,
  buildChunkPlan,
  sliceChunk,
  isRetryableError,
  computeBackoffMs,
  ChunkUploadQueue,
} from '../services/chunkQueue.js';

test('buildChunkPlan splits >1GB file into exact 5 MiB chunks with smaller final chunk', () => {
  const oneGbPlusRemainder = 1024 * 1024 * 1024 + 123456;
  const plan = buildChunkPlan(oneGbPlusRemainder, DEFAULT_CHUNK_SIZE);
  assert.equal(plan.length, 205);
  assert.equal(plan[0].size, DEFAULT_CHUNK_SIZE);
  assert.equal(plan[0].start, 0);
  assert.equal(plan[203].size, DEFAULT_CHUNK_SIZE);
  assert.equal(plan[204].size, 4 * 1024 * 1024 + 123456);
  const sum = plan.reduce((acc, c) => acc + c.size, 0);
  assert.equal(sum, oneGbPlusRemainder);
});

test('sliceChunk extracts exact byte ranges via Blob.slice()', async () => {
  const bytes = new Uint8Array(12);
  for (let i = 0; i < 12; i++) bytes[i] = i;
  const blob = new Blob([bytes]);

  const chunk0 = sliceChunk(blob, 0, 5);
  const chunk1 = sliceChunk(blob, 1, 5);
  const chunk2 = sliceChunk(blob, 2, 5);

  assert.deepEqual([...new Uint8Array(await chunk0.arrayBuffer())], [0, 1, 2, 3, 4]);
  assert.deepEqual([...new Uint8Array(await chunk1.arrayBuffer())], [5, 6, 7, 8, 9]);
  assert.deepEqual([...new Uint8Array(await chunk2.arrayBuffer())], [10, 11]);
});

test('ChunkUploadQueue never exceeds max concurrency of 3', async () => {
  let active = 0;
  let maxActive = 0;

  const queue = new ChunkUploadQueue({
    chunkIndexes: Array.from({ length: 15 }, (_, i) => i),
    concurrency: 3,
    sleepFn: async () => {},
    uploadFn: async () => {
      active += 1;
      maxActive = Math.max(maxActive, active);
      await new Promise((r) => setTimeout(r, 15));
      active -= 1;
    },
  });

  const result = await queue.start();
  assert.equal(maxActive, 3, `Expected maxActive === 3, got ${maxActive}`);
  assert.equal(result.succeeded.length, 15);
  assert.equal(result.failed.length, 0);
});

test('isRetryableError retries network/5xx and never retries 4xx', () => {
  assert.equal(isRetryableError({ status: 0, message: 'Network Error' }), true);
  assert.equal(isRetryableError({ status: 500 }), true);
  assert.equal(isRetryableError({ status: 502 }), true);
  assert.equal(isRetryableError({ status: 503 }), true);
  assert.equal(isRetryableError({ status: 504 }), true);

  assert.equal(isRetryableError({ status: 400 }), false);
  assert.equal(isRetryableError({ status: 401 }), false);
  assert.equal(isRetryableError({ status: 403 }), false);
  assert.equal(isRetryableError({ status: 404 }), false);
  assert.equal(isRetryableError({ status: 409 }), false);
  assert.equal(isRetryableError({ status: 413 }), false);
  assert.equal(isRetryableError({ status: 422 }), false);
  assert.equal(isRetryableError({ status: 0, isCancelled: true }), false);
});

test('computeBackoffMs uses 1s, 2s, 4s exponential backoff with jitter', () => {
  const zeroJitter = () => 0;
  const maxJitter = () => 0.999;

  assert.equal(computeBackoffMs(1, { randomFn: zeroJitter }), 1000);
  assert.equal(computeBackoffMs(2, { randomFn: zeroJitter }), 2000);
  assert.equal(computeBackoffMs(3, { randomFn: zeroJitter }), 4000);

  const j1 = computeBackoffMs(1, { randomFn: maxJitter, maxJitterMs: 250 });
  assert.ok(j1 > 1000 && j1 <= 1250);
});

test('retry executes max 3 retries after initial attempt (4 total) for HTTP 503', async () => {
  let calls = 0;
  const recordedDelays = [];

  const queue = new ChunkUploadQueue({
    chunkIndexes: [0],
    concurrency: 3,
    maxRetries: 3,
    randomFn: () => 0,
    sleepFn: async (ms) => {
      recordedDelays.push(ms);
    },
    uploadFn: async () => {
      calls += 1;
      throw { status: 503, message: 'Service Unavailable' };
    },
  });

  const result = await queue.start();
  assert.equal(calls, 4); // 1 initial + 3 retries
  assert.deepEqual(recordedDelays, [1000, 2000, 4000]);
  assert.equal(result.failed.length, 1);
  assert.equal(result.succeeded.length, 0);
});

test('permanent 400 error fails immediately with zero retries', async () => {
  let calls = 0;
  const queue = new ChunkUploadQueue({
    chunkIndexes: [0],
    concurrency: 3,
    maxRetries: 3,
    sleepFn: async () => {},
    uploadFn: async () => {
      calls += 1;
      throw { status: 400, message: 'Bad checksum' };
    },
  });

  const result = await queue.start();
  assert.equal(calls, 1);
  assert.equal(result.failed.length, 1);
});

test('simulated 30% transient failure rate recovers all chunks cleanly', async () => {
  // Deterministic PRNG sequence with ~30% transient 503s (fails at most twice per chunk)
  const failBudget = new Map();
  let totalFailures = 0;
  let totalAttempts = 0;

  const queue = new ChunkUploadQueue({
    chunkIndexes: Array.from({ length: 20 }, (_, i) => i),
    concurrency: 3,
    maxRetries: 3,
    sleepFn: async () => {},
    uploadFn: async (idx) => {
      totalAttempts += 1;
      const used = failBudget.get(idx) || 0;
      if (used < 1 && idx % 3 === 0) {
        failBudget.set(idx, used + 1);
        totalFailures += 1;
        throw { status: 503, message: 'Simulated transient 503' };
      }
    },
  });

  const result = await queue.start();
  assert.equal(result.succeeded.length, 20);
  assert.equal(result.failed.length, 0);
  assert.ok(totalFailures > 0);
  assert.equal(totalAttempts, 20 + totalFailures);
});

test('pause and resume completes all chunks without duplicate uploads', async () => {
  const uploadedCounts = new Map();
  let pausedOnce = false;

  const queue = new ChunkUploadQueue({
    chunkIndexes: [0, 1, 2, 3, 4, 5],
    concurrency: 3,
    sleepFn: async () => {},
    uploadFn: async (idx, signal) => {
      if (idx === 1 && !pausedOnce) {
        pausedOnce = true;
        queue.pause();
        const err = new Error('Aborted');
        err.name = 'AbortError';
        err.isCancelled = true;
        throw err;
      }
      if (signal.aborted) {
        const err = new Error('Aborted');
        err.name = 'AbortError';
        err.isCancelled = true;
        throw err;
      }
      await new Promise((r) => setTimeout(r, 5));
      if (signal.aborted) {
        const err = new Error('Aborted');
        err.name = 'AbortError';
        err.isCancelled = true;
        throw err;
      }
      uploadedCounts.set(idx, (uploadedCounts.get(idx) || 0) + 1);
    },
  });

  const promise = queue.start();
  await new Promise((r) => setTimeout(r, 30));
  queue.resume();
  const result = await promise;

  assert.deepEqual(result.succeeded, [0, 1, 2, 3, 4, 5]);
  assert.equal(result.failed.length, 0);
  for (const [idx, count] of uploadedCounts.entries()) {
    assert.equal(count, 1, `Chunk #${idx} was uploaded ${count} times instead of 1`);
  }
});

test('retryFailed returns a fresh resolving promise after permanent-like failure clears', async () => {
  let failChunk2 = true;

  const queue = new ChunkUploadQueue({
    chunkIndexes: [0, 1, 2],
    concurrency: 3,
    maxRetries: 1,
    sleepFn: async () => {},
    uploadFn: async (idx) => {
      if (idx === 2 && failChunk2) {
        throw { status: 503, message: 'Temporary outage' };
      }
    },
  });

  const firstResult = await queue.start();
  assert.deepEqual(firstResult.succeeded, [0, 1]);
  assert.equal(firstResult.failed.length, 1);
  assert.equal(firstResult.failed[0].index, 2);

  // Outage clears; retryFailed() must return a promise that resolves when chunk #2 succeeds
  failChunk2 = false;
  const retryPromise = queue.retryFailed();
  assert.equal(typeof retryPromise?.then, 'function');
  const secondResult = await retryPromise;
  assert.deepEqual(secondResult.succeeded, [0, 1, 2]);
  assert.equal(secondResult.failed.length, 0);
});

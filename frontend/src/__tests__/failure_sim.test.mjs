import test from 'node:test';
import assert from 'node:assert/strict';
import { ChunkUploadQueue, buildChunkPlan, DEFAULT_CHUNK_SIZE } from '../services/chunkQueue.js';

test('failure sim: 30% network disconnects + 503s over 50 chunks with max 3 concurrent', async () => {
  const totalChunks = 50;
  let active = 0;
  let maxActive = 0;
  let injectedFailures = 0;
  let retriesObserved = 0;
  const attemptsPerChunk = new Map();

  // Seeded pseudo-random generator for reproducible 30% failure rate
  let seed = 42;
  const nextRand = () => {
    seed = (seed * 1664525 + 1013904223) >>> 0;
    return seed / 0x100000000;
  };

  const queue = new ChunkUploadQueue({
    chunkIndexes: Array.from({ length: totalChunks }, (_, i) => i),
    concurrency: 3,
    maxRetries: 3,
    randomFn: nextRand,
    sleepFn: async () => {},
    onRetry: () => {
      retriesObserved += 1;
    },
    uploadFn: async (idx) => {
      active += 1;
      maxActive = Math.max(maxActive, active);
      try {
        await new Promise((r) => setTimeout(r, 2));
        const attempt = (attemptsPerChunk.get(idx) || 0) + 1;
        attemptsPerChunk.set(idx, attempt);

        // Inject ~30% transient failures (mix of network disconnect status 0 and 502/503 PHP-FPM restart)
        if (attempt <= 3 && nextRand() < 0.30) {
          injectedFailures += 1;
          const err = injectedFailures % 2 === 0
            ? { status: 0, message: 'Network Error (simulated disconnect)' }
            : { status: 502, message: 'Bad Gateway (simulated PHP-FPM restart)' };
          throw err;
        }
      } finally {
        active -= 1;
      }
    },
  });

  const result = await queue.start();
  assert.ok(maxActive <= 3, `Concurrency violated: maxActive=${maxActive}`);
  assert.equal(maxActive, 3, `Expected full concurrency utilization of 3, got ${maxActive}`);
  assert.ok(injectedFailures > 0, 'Expected at least one injected transient failure');
  assert.equal(retriesObserved, injectedFailures);
  assert.equal(result.failed.length, 0, `Unexpected failed chunks: ${JSON.stringify(result.failed)}`);
  assert.equal(result.succeeded.length, totalChunks);
});

test('failure sim: browser refresh mid-upload recovers only missing chunks', async () => {
  const plan = buildChunkPlan(12 * DEFAULT_CHUNK_SIZE + 512, DEFAULT_CHUNK_SIZE); // 13 chunks
  const serverStored = new Set();
  const uploadedOnResume = [];

  // Phase 1: Upload chunks 0..12, simulate browser tab crash/refresh after 5 chunks complete
  const queue1 = new ChunkUploadQueue({
    chunkIndexes: plan.map((c) => c.index),
    concurrency: 3,
    sleepFn: async () => {},
    uploadFn: async (idx) => {
      if (serverStored.size >= 5) {
        queue1.cancel();
        const err = new Error('Tab refreshed');
        err.isCancelled = true;
        throw err;
      }
      serverStored.add(idx);
    },
  });
  await queue1.start();

  // Persist snapshot like localStorage + handshake discovery
  const savedSnapshot = {
    upload_id: '550e8400-e29b-41d4-a716-446655440000',
    uploaded_chunks: [...serverStored].sort((a, b) => a - b),
  };
  assert.ok(savedSnapshot.uploaded_chunks.length >= 5 && savedSnapshot.uploaded_chunks.length < 13);

  // Phase 2: After refresh, handshake returns only missing_chunks
  const missingChunks = plan
    .map((c) => c.index)
    .filter((i) => !savedSnapshot.uploaded_chunks.includes(i));

  const queue2 = new ChunkUploadQueue({
    chunkIndexes: missingChunks,
    concurrency: 3,
    sleepFn: async () => {},
    uploadFn: async (idx) => {
      uploadedOnResume.push(idx);
      serverStored.add(idx);
    },
  });
  const resumeResult = await queue2.start();

  assert.equal(resumeResult.failed.length, 0);
  // None of the already-stored chunks were re-uploaded
  for (const alreadyDone of savedSnapshot.uploaded_chunks) {
    assert.equal(
      uploadedOnResume.includes(alreadyDone),
      false,
      `Chunk #${alreadyDone} was redundantly re-uploaded after refresh`
    );
  }
  assert.equal(serverStored.size, 13);
});

test('failure sim: duplicate retry after PHP-FPM restart converges cleanly', async () => {
  // Server actually wrote chunk #4 before returning 502 (crash between disk write and HTTP response)
  const serverDisk = new Map();
  let duplicateAcks = 0;

  const queue = new ChunkUploadQueue({
    chunkIndexes: [0, 1, 2, 3, 4],
    concurrency: 3,
    maxRetries: 3,
    sleepFn: async () => {},
    uploadFn: async (idx, _signal, attempt) => {
      const payload = `chunk-data-${idx}`;
      if (idx === 4 && attempt === 0) {
        serverDisk.set(idx, payload); // Stored on server!
        throw { status: 502, message: 'PHP-FPM worker restarted before response' };
      }
      if (serverDisk.has(idx)) {
        // Idempotent duplicate check
        assert.equal(serverDisk.get(idx), payload);
        duplicateAcks += 1;
        return { duplicate: true };
      }
      serverDisk.set(idx, payload);
      return { duplicate: false };
    },
  });

  const result = await queue.start();
  assert.equal(result.succeeded.length, 5);
  assert.equal(result.failed.length, 0);
  assert.equal(duplicateAcks, 1);
});

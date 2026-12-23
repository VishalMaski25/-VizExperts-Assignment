/**
 * Robust client-side file fingerprinting using Web Crypto SHA-256.
 *
 * Strategy:
 * - Files <= 64 MiB: full SHA-256 over the entire file content (`full-sha256`).
 *   Server finalization cross-checks this directly against hash_file('sha256').
 * - Files > 64 MiB: sampled SHA-256 (`sampled-v1`) over the file byte size header
 *   plus 5 strategic slices (head 2 MiB, 25% 1 MiB, 50% 1 MiB, 75% 1 MiB, tail 2 MiB).
 *   This avoids reading gigabytes before starting the upload while still providing
 *   strong identity collision resistance independent of filename or lastModified.
 */

const FULL_HASH_THRESHOLD = 64 * 1024 * 1024; // 64 MiB
const HEAD_TAIL_SAMPLE = 2 * 1024 * 1024;     // 2 MiB
const MID_SAMPLE = 1 * 1024 * 1024;           // 1 MiB

function bufferToHex(arrayBuffer) {
  const bytes = new Uint8Array(arrayBuffer);
  let hex = '';
  for (let i = 0; i < bytes.length; i++) {
    hex += bytes[i].toString(16).padStart(2, '0');
  }
  return hex;
}

export async function sha256Blob(blob) {
  const buffer = await blob.arrayBuffer();
  const digest = await crypto.subtle.digest('SHA-256', buffer);
  return bufferToHex(digest);
}

export async function computeFileFingerprint(file, onProgress) {
  if (!globalThis.crypto?.subtle) {
    throw new Error('Web Crypto API (SHA-256) is unavailable. Open the app over HTTPS or localhost.');
  }

  if (file.size <= FULL_HASH_THRESHOLD) {
    onProgress?.(0.5, 'Computing full SHA-256 fingerprint…');
    const hash = await sha256Blob(file);
    onProgress?.(1, 'Fingerprint ready');
    return { fingerprint: hash, mode: 'full-sha256' };
  }

  onProgress?.(0.1, 'Sampling file slices for SHA-256 fingerprint…');

  const encoder = new TextEncoder();
  const header = encoder.encode(`sampled-v1:${file.size}:`);
  const offsets = [
    { start: 0, len: HEAD_TAIL_SAMPLE },
    { start: Math.floor(file.size * 0.25), len: MID_SAMPLE },
    { start: Math.floor(file.size * 0.5), len: MID_SAMPLE },
    { start: Math.floor(file.size * 0.75), len: MID_SAMPLE },
    { start: Math.max(0, file.size - HEAD_TAIL_SAMPLE), len: HEAD_TAIL_SAMPLE },
  ];

  const parts = [header];
  for (let i = 0; i < offsets.length; i++) {
    const { start, len } = offsets[i];
    const end = Math.min(file.size, start + len);
    const sliceBuf = await file.slice(start, end).arrayBuffer();
    parts.push(new Uint8Array(sliceBuf));
    onProgress?.(0.2 + ((i + 1) / offsets.length) * 0.7, 'Sampling file slices for SHA-256 fingerprint…');
  }

  const combined = new Blob(parts);
  const digest = await crypto.subtle.digest('SHA-256', await combined.arrayBuffer());
  onProgress?.(1, 'Fingerprint ready');

  return { fingerprint: bufferToHex(digest), mode: 'sampled-v1' };
}

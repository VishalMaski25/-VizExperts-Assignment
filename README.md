# Large ZIP File Chunk Upload & Resume System

A production-quality, resumable large-file upload system built with **React + Vite + Tailwind CSS + Axios**, **plain PHP 8.2+ (PDO, streams, ZipArchive, PHP-FPM)**, **MySQL 8**, **Nginx**, and **Docker Compose**.

Designed to reliably upload, verify, resume, and inspect `.zip` archives larger than 1 GB using bounded memory and strict concurrency/locking guarantees.

---

## Key Capabilities

- **Exact 5 MiB chunking** via `Blob.slice()` (smaller final chunk as needed).
- **Bounded concurrency queue**: strictly at most **3 active chunk uploads** simultaneously.
- **Retry with exponential backoff + jitter**: max 3 retries after the initial attempt (1s, 2s, 4s + 0–250ms jitter) for network errors and HTTP `5xx` responses; never retries permanent `4xx` errors.
- **File identity fingerprinting** (Web Crypto SHA-256):
  - Files `<= 64 MiB`: full-file SHA-256 (`full-sha256`).
  - Files `> 64 MiB`: sampled SHA-256 (`sampled-v1`) over file byte size + 5 strategic slices (head 2 MiB, 25% 1 MiB, 50% 1 MiB, 75% 1 MiB, tail 2 MiB) so multi-GB files start in < 100 ms without relying on filename or `lastModified`.
- **Browser persistence & resume**: `localStorage` retains `upload_id` and metadata across refreshes. Reselecting the file verifies its fingerprint before resuming missing chunks.
- **Bounded-memory streaming backend**: reads `php://input` in 64 KiB buffers, writes via `fopen('c+b')` / `fseek()` / `fwrite()` at `offset = chunk_index * chunk_size`, and computes incremental SHA-256 without loading whole chunks or files into PHP RAM.
- **Out-of-order & idempotent chunk delivery**: exclusive advisory `flock()` per upload serializes offset writes and metadata consistency across concurrent PHP-FPM workers. Duplicate chunks verify checksums and acknowledge safely; conflicting checksums return `409 Conflict`.
- **Atomic finalization**: MySQL transaction with `SELECT ... FOR UPDATE` and conditional state transition (`UPLOADING -> PROCESSING`) guarantees exactly one worker claims finalization, with stale-lock crash recovery.
- **Full-file SHA-256 integrity hash**: computed server-side with streaming `hash_file('sha256', ...)`. Clearly distinguished from the client identity fingerprint.
- **Safe ZIP central directory peek**: inspects archive entries using PHP `ZipArchive` **without extracting contents**, enforcing limits against ZIP bombs (entry count, uncompressed size, compression ratio) and sanitizing unsafe entry paths.
- **Scheduled cleanup**: CLI script `backend/bin/cleanup.php` purges expired incomplete uploads and orphaned `.part`/`.lock` files while preserving active uploads.

---

## Architecture Overview

```
Browser (React + Vite + Tailwind + Axios)
  ├── Web Crypto SHA-256 Fingerprint & Per-Chunk Checksum
  ├── Blob.slice() 5 MiB Chunks
  └── ChunkUploadQueue (max 3 concurrent, exp backoff + jitter)
           │
           ▼
Nginx (:8080)  [client_max_body_size 8m, fastcgi_request_buffering off]
  ├── /       ──► frontend container (static SPA)
  └── /api/*  ──► PHP-FPM 8.2 (plain PHP, PDO, ZipArchive, 128M RAM)
                    ├── MySQL 8 (uploads, chunks tables, InnoDB, FK + UNIQUE)
                    └── /var/storage (persistent volume OUTSIDE web root)
                          ├── tmp/{uuid}.part + {uuid}.lock
                          └── completed/{uuid}.zip
```

### Project Layout

```
backend/
  public/index.php                  # Front controller & PSR-4 autoloader
  src/Config/{Config,Database}.php  # Env config & PDO singleton
  src/Controllers/UploadController.php
  src/Repositories/{UploadRepository,ChunkRepository}.php
  src/Services/{UploadService,StorageService,ZipInspectorService,ValidationService}.php
  src/Support/{Cors,HttpException,JsonResponse,Logger,Router}.php
  sql/schema.sql                    # MySQL 8 schema
  bin/cleanup.php                   # Scheduled cleanup CLI
  tests/run_tests.php               # Automated PHP test suite
frontend/
  src/services/{api,chunkQueue,fingerprint,format,persistence}.js
  src/components/{Header,DropZone,UploadControls,ProgressStats,ChunkGrid,ResultPanel,ErrorBanner}.jsx
  src/App.jsx
  src/__tests__/chunkQueue.test.mjs # Node.js test suite
docker/
  php/{Dockerfile,php.ini,www.conf}
  nginx/default.conf
docker-compose.yml
.env.example
DEMO_CHECKLIST.md
```

---

## Prerequisites

- **Docker Desktop / Docker Engine** with Compose v2 (`docker compose`)
- For running local unit tests without Docker:
  - PHP 8.2+ (CLI) — `ext-zip` and `ext-pdo_mysql` are installed automatically inside the Docker PHP image
  - Node.js 18+

---

## Quick Start (Docker Compose)

1. Copy environment variables:
   ```bash
   cp .env.example .env
   ```
2. Start the full stack:
   ```bash
   docker compose up --build -d
   ```
3. Open the dashboard:
   - App: `http://localhost:8080`
   - Health check: `http://localhost:8080/api/health`
4. Inspect logs:
   ```bash
   docker compose logs -f php nginx mysql
   ```
5. Stop services (preserving MySQL & uploaded files volumes):
   ```bash
   docker compose down
   ```

---

## Environment Variables

| Variable | Default | Description |
| --- | --- | --- |
| `APP_ENV` | `development` | Set to `production` to disable dev failure simulation & verbose errors |
| `APP_PORT` | `8080` | Host port exposed by Nginx |
| `DB_HOST` / `DB_PORT` | `mysql` / `3306` | MySQL connection host & port |
| `DB_NAME` / `DB_USER` / `DB_PASS` | `zip_uploader` / `zipuser` / `zipsecret` | MySQL credentials |
| `CHUNK_SIZE_BYTES` | `5242880` | Exact 5 MiB chunk size |
| `MAX_FILE_SIZE_BYTES` | `10737418240` | Max upload size (10 GiB default) |
| `RETENTION_HOURS` | `24` | Age threshold for cleaning expired incomplete uploads |
| `PROCESSING_STALE_SECONDS` | `300` | Seconds before a stuck `PROCESSING` lock can be reclaimed |
| `CORS_ALLOWED_ORIGINS` | `*` | Comma-separated allowlist or `*` |
| `API_KEY` | *(empty)* | Optional API key enforced via `X-API-Key` or `Authorization: Bearer` |
| `DEV_FAILURE_SIMULATION_RATE` | `0.0` | Dev-only transient `503` rate (e.g. `0.3` for 30%). Forced to `0.0` in `production` |
| `ZIP_MAX_ENTRIES` | `50000` | Max archive entry count (ZIP bomb protection) |
| `ZIP_MAX_UNCOMPRESSED_BYTES` | `53687091200` | Max declared uncompressed total (50 GiB) |
| `ZIP_MAX_COMPRESSION_RATIO` | `100.0` | Max allowed compression ratio |

---

## API Reference

All responses use a consistent JSON envelope:
- Success: `{ "success": true, "data": { ... } }`
- Error: `{ "success": false, "error": { "code": "...", "message": "...", "details": ... } }`

### `GET /api/health`
Returns database, writable storage, and `ZipArchive` readiness plus public config.

### `POST /api/uploads/handshake`
Discovers an existing resumable/completed upload by `fingerprint` + `total_size`, or creates a new session.
```json
{
  "filename": "archive.zip",
  "total_size": 1073741824,
  "fingerprint": "<64-char sha256 hex>",
  "fingerprint_mode": "sampled-v1",
  "mime_type": "application/zip"
}
```
Returns `201 Created` (new) or `200 OK` (`resumed: true`) with `upload_id`, `uploaded_chunks`, `missing_chunks`, and `uploaded_bytes`.

### `POST /api/uploads/chunk`
Streams raw binary chunk body (`Content-Type: application/octet-stream`).
Required headers (or query params):
- `X-Upload-Id`: UUID v4
- `X-Chunk-Index`: `0 .. total_chunks - 1`
- `X-Chunk-Checksum`: optional (recommended) 64-char hex SHA-256 of chunk bytes

Optional dev-only header: `X-Simulate-Failure: 1` (forces a `503` when `APP_ENV=development`).

### `GET /api/uploads/{id}/status`
Returns upload metadata, `uploaded_chunks`, `missing_chunks`, `progress_percent`, `final_hash`, and `zip_summary`.

### `POST /api/uploads/{id}/finalize`
Atomically transitions `UPLOADING -> PROCESSING`, verifies assembled byte length, computes full-file SHA-256 via `hash_file`, inspects ZIP central directory without extracting, moves file to `completed/`, and returns `final_hash` + `zip_summary`. Calling again on a `COMPLETED` upload returns idempotent `200 OK` (`already_finalized: true`).

### `DELETE /api/uploads/{id}`
Deletes an upload session and removes its `.part`, `.lock`, and completed files. Returns `409 Conflict` if `PROCESSING`.

---

## Database Schema

Located in [`backend/sql/schema.sql`](backend/sql/schema.sql):
- **`uploads`**: `id` (UUID PK), `filename`, `total_size`, `chunk_size`, `total_chunks`, `status` ENUM (`UPLOADING`, `PROCESSING`, `COMPLETED`, `FAILED`, `CANCELLED`), `fingerprint`, `fingerprint_mode`, `final_hash`, `mime_type`, `zip_summary` (JSON), `error_message`, `created_at`, `updated_at`, `completed_at`. Indexed on `(fingerprint, status)` and `(status, updated_at)`.
- **`chunks`**: `id`, `upload_id` (FK -> `uploads.id` ON DELETE CASCADE), `chunk_index`, `chunk_size`, `status`, `checksum`, `received_at`. `UNIQUE(upload_id, chunk_index)`.

---

## Streaming I/O, Nginx & PHP-FPM Behavior

- Nginx is configured with `client_max_body_size 8m`, `client_body_buffer_size 128k`, and `fastcgi_request_buffering off`.
- In Nginx, small request bodies under `client_body_buffer_size` stay in memory; larger 5 MiB chunk bodies are streamed through FastCGI directly to PHP-FPM without buffering the full response or building a giant PHP array. *(Note: if Nginx temp-buffers on very slow clients, it uses its bounded client body temp file outside PHP memory — PHP itself still reads `php://input` strictly in 64 KiB chunks.)*
- PHP-FPM runs with `memory_limit = 128M`, `post_max_size = 8M`, `upload_max_filesize = 8M`.
- Every chunk write reads at most `65536` bytes per `fread()`, immediately updates `hash_update()`, writes with `fwrite()` at `fseek($fp, $chunkIndex * $chunkSize, SEEK_SET)`, then calls `fflush()` + `fsync()` before committing metadata to MySQL.

---

## Concurrency, Locking & Idempotency

1. **Per-upload advisory lock (`flock(LOCK_EX)`)**: stored on `tmp/{uuid}.lock` so concurrent chunks for the *same* upload serialize their file offset seeks and DB metadata checks, while different uploads run fully in parallel.
2. **DB unique constraint (`UNIQUE(upload_id, chunk_index)`)**: prevents duplicate chunk records even across crashes or retries.
3. **Crash window handling**:
   - *Crash after disk write, before DB commit*: chunk is absent from `missing_chunks` on resume, safely rewritten at the exact offset, verified by SHA-256, and committed.
   - *Duplicate retry after DB commit*: matching checksum returns idempotent `200 OK` (`duplicate: true`) after verifying bytes on disk. Conflicting checksum returns `409 Conflict`.
4. **Double-finalize protection**: `SELECT ... FOR UPDATE` inside a MySQL transaction + conditional `UPDATE` claims `PROCESSING`. A second concurrent worker immediately receives `409 Conflict` (`FINALIZATION_IN_PROGRESS`). Stale `PROCESSING` locks older than `PROCESSING_STALE_SECONDS` can be reclaimed after a worker crash.

---

## Scheduled Cleanup

Run manually or via cron inside the PHP container:
```bash
docker compose exec php php /var/www/html/bin/cleanup.php --retention-hours=24
```
Example hourly cron entry:
```cron
0 * * * * docker compose exec -T php php /var/www/html/bin/cleanup.php >> /var/log/zip-cleanup.log 2>&1
```
Only expired `UPLOADING`, `FAILED`, and `CANCELLED` sessions and unreferenced orphaned temp files older than `retention_hours` are removed. `COMPLETED` and active `PROCESSING` uploads are never deleted.

---

## Running Tests

### Frontend Queue & Failure Simulation Tests (Node.js built-in test runner)
```bash
node --test frontend/src/__tests__/chunkQueue.test.mjs frontend/src/__tests__/failure_sim.test.mjs
```
Tests: exact 5 MiB slicing (>1 GB math), `Blob.slice()` byte accuracy, strict max-3 concurrency limit, retryable vs. non-retryable error classification, 1s/2s/4s exponential backoff + jitter, max 3 retries after initial attempt, zero retries on `4xx`, pause/resume without duplicates, `retryFailed()` promise chaining, 30% transient failure rate convergence across 50 chunks, browser refresh recovery, and duplicate retries after simulated PHP-FPM restarts.

### Backend PHP Tests & Multi-Process Failure Simulation
```bash
php backend/tests/run_tests.php
php backend/tests/failure_sim_test.php
```
Or inside Docker (includes `ext-zip` tests):
```bash
docker compose exec php php /var/www/html/tests/run_tests.php
docker compose exec php php /var/www/html/tests/failure_sim_test.php
```

---

## Known Trade-offs & Future Enhancements

- **Sampled fingerprint for >64 MiB files**: drastically speeds up resume discovery for multi-GB archives, though full cryptographic content verification always happens server-side during finalization via `hash_file('sha256')`.
- **Single-node local volume**: `flock()` works reliably across PHP-FPM workers sharing the same Docker volume. For multi-node horizontal scaling, replace local storage with S3-compatible multipart storage or a distributed lock manager (e.g., Redis Redlock).
- **Future enhancements**: resumable downloads, multi-file upload queue, server-sent events (SSE) for real-time finalization progress, and admin dashboard for cleanup/audit history.

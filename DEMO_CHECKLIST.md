# Manual Demo & Verification Checklist

Use this checklist to verify the complete end-to-end Large ZIP Chunk Upload & Resume flow once Docker Compose is running.

> **Note:** Never fabricate test results or screenshots. Record actual observed values (file sizes, SHA-256 hashes, timestamps) during your own run.

---

## 0. Start the Environment

```bash
cp .env.example .env
# Optional: enable 30% simulated transient 503 failures for demo
# Set DEV_FAILURE_SIMULATION_RATE=0.3 in .env

docker compose up --build -d
curl -s http://localhost:8080/api/health
```
- [ ] Health endpoint reports `"status": "ok"` with `database: true`, `storage_writable: true`, `zip_extension: true`.
- [ ] Open `http://localhost:8080` — header shows **Backend Ready**.

---

## 1. Large ZIP Upload (> 1 GB) & Concurrency Check

1. Prepare a real `.zip` archive > 1 GB (or a smaller valid `.zip` if disk space is limited).
2. Open browser DevTools → **Network** tab.
3. Drag and drop the `.zip` file into the dashboard drop zone.
4. Click **Start Upload**.
- [ ] Fingerprint badge displays quickly (`sampled-v1` for > 64 MiB, `full-sha256` for <= 64 MiB).
- [ ] In DevTools Network tab, at most **3** `POST /api/uploads/chunk` requests are active simultaneously.
- [ ] Chunk grid cells transition **Pending → Uploading → Success**.
- [ ] Transfer speed (MB/s), ETA, and active workers (`0..3 / 3`) update live.

---

## 2. Simulated 30% Transient Failure & Exponential Backoff

1. In `.env`, set `APP_ENV=development` and `DEV_FAILURE_SIMULATION_RATE=0.3`.
2. Restart PHP container: `docker compose restart php`.
3. Upload a multi-chunk `.zip`.
- [ ] Header shows badge **Dev Fail Sim: 30%**.
- [ ] Some `POST /api/uploads/chunk` calls return `503 Service Unavailable`.
- [ ] Activity Log shows retry backoff messages (`1s`, `2s`, `4s` + jitter) and retries counter increments.
- [ ] All chunks eventually turn green (**Success**) and finalize cleanly.

---

## 3. Pause, Network Disconnect & Browser Refresh Resume

1. Start uploading a large `.zip`.
2. Wait until ~30–50% of chunks are green (**Success**).
3. Either click **Pause**, toggle DevTools **Offline**, or refresh the browser tab (`F5`).
- [ ] After refresh, an amber banner appears: **Incomplete upload found from previous session**, showing the filename, size, and short upload ID.
4. Click **Reselect File** and pick the *same* `.zip` file.
- [ ] Activity Log confirms fingerprint verified and handshake reports `resumed: true`.
- [ ] Already-uploaded chunks start green (**Success**) immediately without being re-uploaded.
5. Click **Start Upload** to upload only the remaining missing chunks.

---

## 4. PHP-FPM Restart Recovery

1. During an active upload (around 40% complete), restart the PHP-FPM container:
   ```bash
   docker compose restart php
   ```
2. Wait 5–10 seconds for PHP-FPM to come back healthy.
3. Click **Resume** (or refresh & reselect).
- [ ] Previously committed chunks remain intact in MySQL and on the persistent Docker volume.
- [ ] Upload completes with zero corruption.

---

## 5. Final SHA-256 & Safe ZIP Preview

Once all chunks finish uploading, finalization runs automatically.
- [ ] **Result Panel** displays:
  - **Final Content Integrity Hash** (server `hash_file('sha256')`).
  - **Upload Identity Fingerprint** (distinct label & mode).
  - **ZIP Contents Preview** with safe top-level filenames, entry count, uncompressed bytes, and compression ratio.
- [ ] Verify independently against the local file:
  - Windows PowerShell: `Get-FileHash -Algorithm SHA256 path\to\file.zip`
  - Linux/macOS: `sha256sum path/to/file.zip`
  - Both hashes match character-for-character.
- [ ] Confirm archive was **never extracted** inside container storage:
  ```bash
  docker compose exec php ls -la /var/storage/completed
  ```

---

## 6. Cleanup Script Verification

```bash
docker compose exec php php /var/www/html/bin/cleanup.php --retention-hours=24
```
- [ ] Returns JSON summary with `deleted_upload_count` and `removed_orphan_count`.
- [ ] Active/completed uploads remain untouched.

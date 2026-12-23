const STORAGE_KEY = 'zip_uploader_active_session_v1';

export function saveUploadSession(session) {
  try {
    const payload = {
      upload_id: session.upload_id,
      filename: session.filename,
      total_size: session.total_size,
      chunk_size: session.chunk_size,
      total_chunks: session.total_chunks,
      fingerprint: session.fingerprint,
      fingerprint_mode: session.fingerprint_mode,
      status: session.status,
      uploaded_chunks: session.uploaded_chunks || [],
      saved_at: new Date().toISOString(),
    };
    localStorage.setItem(STORAGE_KEY, JSON.stringify(payload));
  } catch {
    // Ignore storage quota or private mode failures
  }
}

export function loadUploadSession() {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw);
    if (!parsed || typeof parsed.upload_id !== 'string' || typeof parsed.fingerprint !== 'string') {
      return null;
    }
    return parsed;
  } catch {
    return null;
  }
}

export function clearUploadSession() {
  try {
    localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Ignore
  }
}

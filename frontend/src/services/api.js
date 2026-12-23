import axios from 'axios';

const API_BASE = (import.meta.env?.VITE_API_BASE_URL || '/api').replace(/\/$/, '');

const apiClient = axios.create({
  baseURL: API_BASE,
  timeout: 60000,
});

let apiKeyValue = '';

export function setApiKey(key) {
  apiKeyValue = (key || '').trim();
}

apiClient.interceptors.request.use((config) => {
  if (apiKeyValue) {
    config.headers = config.headers || {};
    config.headers['X-API-Key'] = apiKeyValue;
  }
  return config;
});

export function extractApiError(error) {
  if (
    axios.isCancel(error) ||
    error?.code === 'ERR_CANCELED' ||
    error?.name === 'AbortError' ||
    error?.name === 'CanceledError'
  ) {
    return { code: 'CANCELLED', message: 'Upload aborted', status: 0, isCancelled: true };
  }
  if (error?.response) {
    const data = error.response.data;
    const errObj = data?.error || {};
    return {
      code: errObj.code || `HTTP_${error.response.status}`,
      message: errObj.message || `Server responded with HTTP ${error.response.status}`,
      status: error.response.status,
      details: errObj.details || null,
      isCancelled: false,
    };
  }
  return {
    code: error?.code || 'NETWORK_ERROR',
    message: error?.message || 'Network connection error',
    status: 0,
    isCancelled: false,
  };
}

export async function checkHealth() {
  const { data } = await apiClient.get('/health', { timeout: 5000 });
  return data.data;
}

export async function handshakeUpload(payload) {
  const { data } = await apiClient.post('/uploads/handshake', payload);
  return data.data;
}

export async function uploadChunk({
  uploadId,
  chunkIndex,
  chunkBlob,
  checksum,
  signal,
  onUploadProgress,
  simulateFailure = false,
}) {
  const headers = {
    'Content-Type': 'application/octet-stream',
    'X-Upload-Id': uploadId,
    'X-Chunk-Index': String(chunkIndex),
    'X-Chunk-Checksum': checksum,
    'X-Chunk-Size': String(chunkBlob.size),
  };
  if (simulateFailure) {
    headers['X-Simulate-Failure'] = '1';
  }

  const { data } = await apiClient.post('/uploads/chunk', chunkBlob, {
    headers,
    signal,
    onUploadProgress,
    maxBodyLength: Infinity,
    maxContentLength: Infinity,
    timeout: 120000,
  });
  return data.data;
}

export async function getUploadStatus(uploadId) {
  const { data } = await apiClient.get(`/uploads/${encodeURIComponent(uploadId)}/status`);
  return data.data;
}

export async function finalizeUpload(uploadId, expectedHash = null) {
  const body = expectedHash ? { expected_hash: expectedHash } : {};
  const { data } = await apiClient.post(`/uploads/${encodeURIComponent(uploadId)}/finalize`, body, {
    timeout: 300000, // Allow time for SHA-256 hashing of multi-GB archives
  });
  return data.data;
}

export async function deleteUpload(uploadId) {
  const { data } = await apiClient.delete(`/uploads/${encodeURIComponent(uploadId)}`);
  return data.data;
}

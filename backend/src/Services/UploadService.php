<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Repositories\ChunkRepository;
use App\Repositories\UploadRepository;
use App\Support\HttpException;
use App\Support\Logger;
use PDO;
use Throwable;

final class UploadService
{
    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly UploadRepository $uploads,
        private readonly ChunkRepository $chunks,
        private readonly StorageService $storage,
        private readonly ZipInspectorService $zipInspector,
        private readonly ValidationService $validator,
        private readonly Logger $logger
    ) {
    }

    /**
     * POST /api/uploads/handshake
     * Discovers an existing resumable/completed upload by fingerprint + total_size,
     * or initializes a brand new upload session.
     */
    public function handshake(array $payload): array
    {
        $filename = $this->validator->sanitizeFilename((string) ($payload['filename'] ?? ''));
        $totalSize = $this->validator->validateTotalSize($payload['total_size'] ?? null);
        $fingerprint = $this->validator->validateSha256((string) ($payload['fingerprint'] ?? ''), 'fingerprint');
        $fingerprintMode = $this->validator->validateFingerprintMode($payload['fingerprint_mode'] ?? null);
        $mimeType = $this->validator->validateMimeType(isset($payload['mime_type']) ? (string) $payload['mime_type'] : null);

        $chunkSize = $this->config->chunkSize;
        $totalChunks = (int) ceil($totalSize / $chunkSize);

        $existing = $this->uploads->findResumableByFingerprint($fingerprint, $totalSize);
        if ($existing !== null) {
            $uploadedIndexes = $this->chunks->listReceivedIndexes($existing['id']);
            $missingIndexes = $this->computeMissingIndexes($existing['total_chunks'], $uploadedIndexes);
            $uploadedBytes = $this->chunks->sumReceivedBytes($existing['id']);

            $this->logger->info('Handshake matched existing upload', [
                'upload_id' => $existing['id'],
                'status' => $existing['status'],
                'uploaded_chunks' => count($uploadedIndexes),
                'total_chunks' => $existing['total_chunks'],
            ]);

            return [
                'upload_id' => $existing['id'],
                'resumed' => true,
                'status' => $existing['status'],
                'filename' => $existing['filename'],
                'total_size' => $existing['total_size'],
                'chunk_size' => $existing['chunk_size'],
                'total_chunks' => $existing['total_chunks'],
                'fingerprint' => $existing['fingerprint'],
                'fingerprint_mode' => $existing['fingerprint_mode'],
                'uploaded_chunks' => $uploadedIndexes,
                'missing_chunks' => $missingIndexes,
                'uploaded_bytes' => $uploadedBytes,
                'final_hash' => $existing['final_hash'],
                'zip_summary' => $existing['zip_summary'],
                'created_at' => $existing['created_at'],
                'updated_at' => $existing['updated_at'],
                'completed_at' => $existing['completed_at'],
            ];
        }

        $uploadId = $this->generateUuidV4();
        $created = $this->uploads->create([
            'id' => $uploadId,
            'filename' => $filename,
            'total_size' => $totalSize,
            'chunk_size' => $chunkSize,
            'total_chunks' => $totalChunks,
            'fingerprint' => $fingerprint,
            'fingerprint_mode' => $fingerprintMode,
            'mime_type' => $mimeType,
        ]);

        $this->logger->info('Handshake created new upload', [
            'upload_id' => $uploadId,
            'filename' => $filename,
            'total_size' => $totalSize,
            'total_chunks' => $totalChunks,
        ]);

        return [
            'upload_id' => $created['id'],
            'resumed' => false,
            'status' => $created['status'],
            'filename' => $created['filename'],
            'total_size' => $created['total_size'],
            'chunk_size' => $created['chunk_size'],
            'total_chunks' => $created['total_chunks'],
            'fingerprint' => $created['fingerprint'],
            'fingerprint_mode' => $created['fingerprint_mode'],
            'uploaded_chunks' => [],
            'missing_chunks' => range(0, $totalChunks - 1),
            'uploaded_bytes' => 0,
            'final_hash' => null,
            'zip_summary' => null,
            'created_at' => $created['created_at'],
            'updated_at' => $created['updated_at'],
            'completed_at' => null,
        ];
    }

    /**
     * POST /api/uploads/chunk
     * Streams a single chunk body into the upload's .part file at offset = chunk_index * chunk_size
     * under an exclusive advisory flock(), verifies SHA-256 checksum, and commits metadata idempotently.
     *
     * @param resource $inputStream
     */
    public function uploadChunk(
        string $rawUploadId,
        mixed $rawChunkIndex,
        ?string $rawChecksum,
        $inputStream,
        bool $forceSimulateFailure = false,
        ?string $rawDeclaredChunkSize = null
    ): array {
        $this->maybeSimulateTransientFailure($forceSimulateFailure, $rawUploadId, $rawChunkIndex);

        $uploadId = $this->validator->validateUuid($rawUploadId, 'upload_id');
        // Fast fail before creating a .lock file for unknown upload IDs
        if ($this->uploads->findById($uploadId) === null) {
            throw new HttpException(404, 'Upload session not found', 'UPLOAD_NOT_FOUND');
        }
        $expectedChecksum = ($rawChecksum !== null && trim($rawChecksum) !== '')
            ? $this->validator->validateSha256($rawChecksum, 'checksum')
            : null;

        return $this->storage->withUploadLock($uploadId, function () use (
            $uploadId,
            $rawChunkIndex,
            $expectedChecksum,
            $rawDeclaredChunkSize,
            $inputStream
        ): array {
            // Re-fetch upload state INSIDE the exclusive file lock to prevent races with finalize()/delete()
            $upload = $this->uploads->findById($uploadId);
            if ($upload === null) {
                throw new HttpException(404, 'Upload session not found', 'UPLOAD_NOT_FOUND');
            }
            if ($upload['status'] === 'COMPLETED') {
                throw new HttpException(409, 'Upload is already completed', 'UPLOAD_ALREADY_COMPLETED');
            }
            if ($upload['status'] === 'CANCELLED') {
                throw new HttpException(409, 'Upload has been cancelled', 'UPLOAD_CANCELLED');
            }
            if ($upload['status'] === 'PROCESSING') {
                throw new HttpException(409, 'Upload is currently finalizing', 'UPLOAD_PROCESSING');
            }

            $chunkIndex = $this->validator->validateChunkIndex($rawChunkIndex, $upload['total_chunks']);
            $expectedSize = $this->validator->expectedChunkSize(
                $upload['total_size'],
                $upload['chunk_size'],
                $chunkIndex,
                $upload['total_chunks']
            );
            $this->validator->validateDeclaredChunkSize($rawDeclaredChunkSize, $expectedSize);

            if ($upload['chunk_size'] <= 0 || $chunkIndex > intdiv(PHP_INT_MAX, $upload['chunk_size'])) {
                throw new HttpException(400, 'Chunk offset overflow', 'INVALID_OFFSET');
            }
            $offset = $chunkIndex * $upload['chunk_size'];

            // Re-check DB chunk state inside the file lock for strong consistency across workers
            $existingChunk = $this->chunks->findByUploadAndIndex($uploadId, $chunkIndex);
            if ($existingChunk !== null) {
                if ($expectedChecksum !== null) {
                    if (!hash_equals($existingChunk['checksum'], $expectedChecksum)) {
                        throw new HttpException(
                            409,
                            'Chunk already uploaded with a different checksum',
                            'CHUNK_CHECKSUM_CONFLICT',
                            [
                                'chunk_index' => $chunkIndex,
                                'stored_checksum' => $existingChunk['checksum'],
                                'received_checksum' => $expectedChecksum,
                            ]
                        );
                    }
                    // Verify bytes on disk still match recorded checksum (guards against crash/truncation)
                    $diskHash = $this->storage->hashChunkOnDisk($uploadId, $offset, $expectedSize);
                    if ($diskHash !== null && hash_equals($existingChunk['checksum'], $diskHash)) {
                        $this->logger->info('Duplicate chunk acknowledged idempotently', [
                            'upload_id' => $uploadId,
                            'chunk_index' => $chunkIndex,
                        ]);
                        return [
                            'upload_id' => $uploadId,
                            'chunk_index' => $chunkIndex,
                            'chunk_size' => $existingChunk['chunk_size'],
                            'checksum' => $existingChunk['checksum'],
                            'status' => 'UPLOADED',
                            'duplicate' => true,
                        ];
                    }
                    // Disk copy missing or corrupted despite DB record -> safely rewrite below
                    $this->logger->warning('Rewriting chunk because disk copy differed from DB record', [
                        'upload_id' => $uploadId,
                        'chunk_index' => $chunkIndex,
                    ]);
                } else {
                    // No client checksum supplied; stream incoming bytes through and compare
                    $streamHash = $this->computeStreamHashAndDiscard($inputStream, $expectedSize);
                    if (!hash_equals($existingChunk['checksum'], $streamHash)) {
                        throw new HttpException(
                            409,
                            'Chunk already uploaded with different content',
                            'CHUNK_CHECKSUM_CONFLICT'
                        );
                    }
                    return [
                        'upload_id' => $uploadId,
                        'chunk_index' => $chunkIndex,
                        'chunk_size' => $existingChunk['chunk_size'],
                        'checksum' => $existingChunk['checksum'],
                        'status' => 'UPLOADED',
                        'duplicate' => true,
                    ];
                }
            }

            // Perform bounded staging + checksum verification + offset-based write to disk
            $writeResult = $this->storage->writeChunkFromStream(
                $uploadId,
                $offset,
                $expectedSize,
                $inputStream,
                $expectedChecksum
            );

            // Commit chunk metadata + upload timestamp atomically in a DB transaction
            $this->pdo->beginTransaction();
            try {
                if ($existingChunk === null) {
                    $this->chunks->recordUploaded(
                        $uploadId,
                        $chunkIndex,
                        $writeResult['bytes_written'],
                        $writeResult['checksum']
                    );
                }
                $this->uploads->touch($uploadId);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw new HttpException(500, 'Failed to commit chunk metadata', 'CHUNK_DB_COMMIT_FAILED', [], $e);
            }

            return [
                'upload_id' => $uploadId,
                'chunk_index' => $chunkIndex,
                'chunk_size' => $writeResult['bytes_written'],
                'checksum' => $writeResult['checksum'],
                'status' => 'UPLOADED',
                'duplicate' => $existingChunk !== null,
            ];
        });
    }

    /**
     * GET /api/uploads/{id}/status
     */
    public function getStatus(string $rawUploadId): array
    {
        $uploadId = $this->validator->validateUuid($rawUploadId, 'upload_id');
        $upload = $this->uploads->findById($uploadId);
        if ($upload === null) {
            throw new HttpException(404, 'Upload session not found', 'UPLOAD_NOT_FOUND');
        }

        $uploadedIndexes = $this->chunks->listReceivedIndexes($uploadId);
        $missingIndexes = $this->computeMissingIndexes($upload['total_chunks'], $uploadedIndexes);
        $uploadedBytes = $this->chunks->sumReceivedBytes($uploadId);
        $progress = $upload['total_size'] > 0
            ? round(($uploadedBytes / $upload['total_size']) * 100, 2)
            : 0.0;

        return [
            'upload_id' => $upload['id'],
            'filename' => $upload['filename'],
            'status' => $upload['status'],
            'total_size' => $upload['total_size'],
            'chunk_size' => $upload['chunk_size'],
            'total_chunks' => $upload['total_chunks'],
            'uploaded_chunks' => $uploadedIndexes,
            'missing_chunks' => $missingIndexes,
            'uploaded_bytes' => $uploadedBytes,
            'progress_percent' => min(100.0, $progress),
            'fingerprint' => $upload['fingerprint'],
            'fingerprint_mode' => $upload['fingerprint_mode'],
            'final_hash' => $upload['final_hash'],
            'zip_summary' => $upload['zip_summary'],
            'error_message' => $upload['error_message'],
            'created_at' => $upload['created_at'],
            'updated_at' => $upload['updated_at'],
            'completed_at' => $upload['completed_at'],
        ];
    }

    /**
     * POST /api/uploads/{id}/finalize
     * Uses a DB transaction + SELECT FOR UPDATE / atomic conditional state transition so
     * exactly one worker claims UPLOADING -> PROCESSING. Computes full-file SHA-256 via hash_file
     * and inspects the ZIP central directory without extracting.
     */
    public function finalize(string $rawUploadId, ?string $expectedFullHash = null): array
    {
        $uploadId = $this->validator->validateUuid($rawUploadId, 'upload_id');
        if ($expectedFullHash !== null && trim($expectedFullHash) !== '') {
            $expectedFullHash = $this->validator->validateSha256($expectedFullHash, 'expected_hash');
        } else {
            $expectedFullHash = null;
        }

        // Phase A: Atomic DB claim inside transaction
        $this->pdo->beginTransaction();
        try {
            $upload = $this->uploads->findByIdForUpdate($uploadId);
            if ($upload === null) {
                $this->pdo->rollBack();
                throw new HttpException(404, 'Upload session not found', 'UPLOAD_NOT_FOUND');
            }

            if ($upload['status'] === 'COMPLETED') {
                $this->pdo->commit();
                return [
                    'upload_id' => $upload['id'],
                    'status' => 'COMPLETED',
                    'filename' => $upload['filename'],
                    'total_size' => $upload['total_size'],
                    'final_hash' => $upload['final_hash'],
                    'fingerprint' => $upload['fingerprint'],
                    'fingerprint_mode' => $upload['fingerprint_mode'],
                    'zip_summary' => $upload['zip_summary'],
                    'completed_at' => $upload['completed_at'],
                    'already_finalized' => true,
                ];
            }

            if ($upload['status'] === 'CANCELLED') {
                $this->pdo->rollBack();
                throw new HttpException(409, 'Upload has been cancelled', 'UPLOAD_CANCELLED');
            }

            // Verify all chunks are recorded before claiming PROCESSING
            $receivedCount = $this->chunks->countReceived($uploadId);
            if ($receivedCount !== $upload['total_chunks']) {
                $uploadedIndexes = $this->chunks->listReceivedIndexes($uploadId);
                $missing = $this->computeMissingIndexes($upload['total_chunks'], $uploadedIndexes);
                $this->pdo->rollBack();
                throw new HttpException(
                    409,
                    sprintf('Cannot finalize: %d of %d chunks missing', count($missing), $upload['total_chunks']),
                    'INCOMPLETE_UPLOAD',
                    ['missing_chunks' => $missing]
                );
            }

            $claimed = $this->uploads->claimProcessing($uploadId, $this->config->processingStaleSeconds);
            if (!$claimed) {
                $this->pdo->rollBack();
                throw new HttpException(
                    409,
                    'Finalization is already in progress by another worker',
                    'FINALIZATION_IN_PROGRESS'
                );
            }

            $this->pdo->commit();
        } catch (HttpException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new HttpException(500, 'Failed to claim finalization lock', 'FINALIZE_LOCK_ERROR', [], $e);
        }

        // Phase B: Verify disk file, compute full SHA-256, inspect ZIP central directory, move to completed/
        try {
            return $this->storage->withUploadLock($uploadId, function () use ($uploadId, $upload, $expectedFullHash): array {
                $partPath = $this->storage->getPartPath($uploadId);
                $completedPath = $this->storage->getCompletedPath($uploadId);

                // Recovery: if previous worker moved file before updating DB to COMPLETED
                $targetPath = is_file($partPath) ? $partPath : (is_file($completedPath) ? $completedPath : null);
                if ($targetPath === null) {
                    throw new HttpException(500, 'Assembled upload file is missing on storage', 'FILE_MISSING');
                }

                $actualSize = $this->storage->getFileSize($targetPath);
                if ($actualSize !== $upload['total_size']) {
                    throw new HttpException(
                        422,
                        sprintf('Assembled file size mismatch: expected %d, got %d', $upload['total_size'], $actualSize),
                        'SIZE_MISMATCH'
                    );
                }

                // Full-file SHA-256 via streaming hash_file (bounded PHP memory)
                $finalHash = $this->storage->computeFileSha256($targetPath);

                // Optional comparison against client-provided full SHA-256
                if ($expectedFullHash !== null && !hash_equals($expectedFullHash, $finalHash)) {
                    throw new HttpException(
                        422,
                        'Final file SHA-256 does not match expected client hash',
                        'FINAL_HASH_MISMATCH',
                        ['expected' => $expectedFullHash, 'actual' => $finalHash]
                    );
                }
                if ($upload['fingerprint_mode'] === 'full-sha256' && !hash_equals($upload['fingerprint'], $finalHash)) {
                    throw new HttpException(
                        422,
                        'Final file SHA-256 does not match full-file upload fingerprint',
                        'FINGERPRINT_MISMATCH',
                        ['fingerprint' => $upload['fingerprint'], 'actual' => $finalHash]
                    );
                }

                // Peek ZIP central directory WITHOUT extracting contents
                $zipSummary = $this->zipInspector->inspect($targetPath);

                // Move atomically to completed directory if not already moved
                if ($targetPath === $partPath) {
                    $this->storage->movePartToCompleted($uploadId);
                }

                $this->uploads->markCompleted($uploadId, $finalHash, $zipSummary);
                $updated = $this->uploads->findById($uploadId);

                $this->logger->info('Upload finalized successfully', [
                    'upload_id' => $uploadId,
                    'final_hash' => $finalHash,
                    'entry_count' => $zipSummary['entry_count'] ?? 0,
                ]);

                return [
                    'upload_id' => $uploadId,
                    'status' => 'COMPLETED',
                    'filename' => $upload['filename'],
                    'total_size' => $upload['total_size'],
                    'final_hash' => $finalHash,
                    'fingerprint' => $upload['fingerprint'],
                    'fingerprint_mode' => $upload['fingerprint_mode'],
                    'zip_summary' => $zipSummary,
                    'completed_at' => $updated['completed_at'] ?? gmdate('Y-m-d H:i:s.v'),
                    'already_finalized' => false,
                ];
            });
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $this->uploads->markFailed($uploadId, $message);
            $this->logger->error('Upload finalization failed', [
                'upload_id' => $uploadId,
                'error' => $message,
            ]);
            if ($e instanceof HttpException) {
                throw $e;
            }
            throw new HttpException(500, 'Upload finalization failed: ' . $message, 'FINALIZATION_FAILED', [], $e);
        }
    }

    /**
     * DELETE /api/uploads/{id}
     * Cancels and cleans up an upload session and its stored files.
     */
    public function delete(string $rawUploadId): array
    {
        $uploadId = $this->validator->validateUuid($rawUploadId, 'upload_id');
        // Fast fail before creating a .lock file for unknown upload IDs
        if ($this->uploads->findById($uploadId) === null) {
            throw new HttpException(404, 'Upload session not found', 'UPLOAD_NOT_FOUND');
        }

        $this->storage->withUploadLock($uploadId, function () use ($uploadId): void {
            $upload = $this->uploads->findById($uploadId);
            if ($upload === null) {
                throw new HttpException(404, 'Upload session not found', 'UPLOAD_NOT_FOUND');
            }
            if ($upload['status'] === 'PROCESSING') {
                throw new HttpException(409, 'Cannot delete an upload while finalization is running', 'UPLOAD_PROCESSING');
            }
            $this->uploads->deleteById($uploadId);
            foreach ([$this->storage->getPartPath($uploadId), $this->storage->getCompletedPath($uploadId)] as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        });

        $lockPath = $this->storage->getLockPath($uploadId);
        if (is_file($lockPath)) {
            @unlink($lockPath);
        }

        $this->logger->info('Upload deleted', ['upload_id' => $uploadId]);

        return [
            'upload_id' => $uploadId,
            'deleted' => true,
        ];
    }

    /**
     * Runs scheduled cleanup of expired incomplete uploads and orphaned temporary files.
     */
    public function cleanupExpired(?int $retentionHours = null): array
    {
        $hours = $retentionHours ?? $this->config->retentionHours;
        $expired = $this->uploads->findExpiredIncomplete($hours);
        $deletedUploads = [];

        foreach ($expired as $upload) {
            $id = $upload['id'];
            $this->uploads->deleteById($id);
            $this->storage->deleteUploadFiles($id);
            $deletedUploads[] = $id;
        }

        $activeIds = $this->uploads->findAllActiveIds();
        $orphanedFiles = $this->storage->cleanupOrphanedTempFiles($activeIds, $hours);

        return [
            'retention_hours' => $hours,
            'deleted_uploads' => $deletedUploads,
            'deleted_upload_count' => count($deletedUploads),
            'removed_orphan_files' => $orphanedFiles,
            'removed_orphan_count' => count($orphanedFiles),
        ];
    }

    /**
     * @param int[] $uploadedIndexes
     * @return int[]
     */
    private function computeMissingIndexes(int $totalChunks, array $uploadedIndexes): array
    {
        $uploadedSet = array_flip($uploadedIndexes);
        $missing = [];
        for ($i = 0; $i < $totalChunks; $i++) {
            if (!isset($uploadedSet[$i])) {
                $missing[] = $i;
            }
        }
        return $missing;
    }

    /**
     * @param resource $inputStream
     */
    private function computeStreamHashAndDiscard($inputStream, int $expectedSize): string
    {
        $ctx = hash_init('sha256');
        $bytes = 0;
        while (!feof($inputStream)) {
            $buf = fread($inputStream, Config::STREAM_READ_BYTES);
            if ($buf === false || $buf === '') {
                break;
            }
            $bytes += strlen($buf);
            if ($bytes > $expectedSize) {
                throw new HttpException(400, 'Duplicate chunk payload exceeds expected size', 'CHUNK_TOO_LARGE');
            }
            hash_update($ctx, $buf);
        }
        if ($bytes !== $expectedSize) {
            throw new HttpException(400, 'Duplicate chunk size mismatch', 'CHUNK_SIZE_MISMATCH');
        }
        return hash_final($ctx);
    }

    private function maybeSimulateTransientFailure(bool $forceHeader, string $uploadId, mixed $chunkIndex): void
    {
        if (!$this->config->isDevelopment()) {
            return;
        }
        $rate = $this->config->devFailureSimulationRate;
        $shouldFail = $forceHeader || ($rate > 0.0 && (mt_rand(1, 10000) / 10000) <= $rate);
        if ($shouldFail) {
            $this->logger->warning('Simulated transient 503 failure (dev mode)', [
                'upload_id' => $uploadId,
                'chunk_index' => $chunkIndex,
                'rate' => $rate,
            ]);
            throw new HttpException(
                503,
                'Simulated transient server failure (development mode)',
                'SIMULATED_TRANSIENT_FAILURE',
                ['retryable' => true]
            );
        }
    }

    private function generateUuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}

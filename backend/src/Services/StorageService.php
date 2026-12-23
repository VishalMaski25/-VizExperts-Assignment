<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Support\HttpException;
use RuntimeException;

final class StorageService
{
    public function __construct(private readonly Config $config)
    {
        $this->ensureDirectories();
    }

    public function ensureDirectories(): void
    {
        foreach ([$this->config->storagePath, $this->config->tmpPath, $this->config->completedPath] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException("Failed to create storage directory: {$dir}");
            }
        }
    }

    public function getPartPath(string $uploadId): string
    {
        $this->assertSafeId($uploadId);
        return $this->config->tmpPath . DIRECTORY_SEPARATOR . $uploadId . '.part';
    }

    public function getLockPath(string $uploadId): string
    {
        $this->assertSafeId($uploadId);
        return $this->config->tmpPath . DIRECTORY_SEPARATOR . $uploadId . '.lock';
    }

    public function getCompletedPath(string $uploadId): string
    {
        $this->assertSafeId($uploadId);
        return $this->config->completedPath . DIRECTORY_SEPARATOR . $uploadId . '.zip';
    }

    /**
     * Executes a callback while holding an exclusive advisory flock() on the upload's lock file.
     * Ensures offset-based writes and metadata checks cannot interleave across concurrent PHP-FPM workers.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withUploadLock(string $uploadId, callable $callback): mixed
    {
        $this->ensureDirectories();
        $lockPath = $this->getLockPath($uploadId);
        $lockFp = @fopen($lockPath, 'c+b');
        if ($lockFp === false) {
            throw new HttpException(500, 'Failed to acquire storage lock file', 'LOCK_OPEN_FAILED');
        }

        try {
            if (!flock($lockFp, LOCK_EX)) {
                throw new HttpException(503, 'Could not acquire exclusive upload lock', 'LOCK_TIMEOUT');
            }
            return $callback();
        } finally {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }

    /**
     * Streams bytes from an input resource (e.g. php://input) into a bounded staging temp stream
     * (php://temp/maxmemory:262144 — max 256 KiB RAM before spilling to disk), verifies exact byte
     * count and SHA-256 checksum, and ONLY THEN writes the verified bytes to the .part file at the
     * exact byte offset using bounded 64 KiB reads/writes.
     *
     * This guarantees truncated streams or bad-checksum retries NEVER corrupt the target .part file.
     *
     * @param resource $inputStream
     * @return array{bytes_written: int, checksum: string}
     */
    public function writeChunkFromStream(
        string $uploadId,
        int $offset,
        int $expectedSize,
        $inputStream,
        ?string $expectedChecksum = null
    ): array {
        if ($offset < 0) {
            throw new HttpException(400, 'Invalid negative write offset', 'INVALID_OFFSET');
        }
        if ($expectedSize <= 0) {
            throw new HttpException(400, 'Expected chunk size must be positive', 'INVALID_CHUNK_SIZE');
        }

        // Bounded-memory staging stream: spills to OS temp file beyond 256 KiB
        $stageFp = @fopen('php://temp/maxmemory:262144', 'r+b');
        if ($stageFp === false) {
            throw new HttpException(500, 'Failed to open staging stream', 'STORAGE_OPEN_FAILED');
        }

        $hashCtx = hash_init('sha256');
        $bytesStaged = 0;

        try {
            // Phase 1: Bounded read from php://input into staging stream + incremental SHA-256
            while (!feof($inputStream)) {
                $buffer = fread($inputStream, Config::STREAM_READ_BYTES);
                if ($buffer === false) {
                    throw new HttpException(400, 'Error reading request stream', 'STREAM_READ_ERROR');
                }
                if ($buffer === '') {
                    break;
                }

                $len = strlen($buffer);
                if ($bytesStaged + $len > $expectedSize) {
                    throw new HttpException(
                        400,
                        sprintf('Chunk exceeds expected size of %d bytes', $expectedSize),
                        'CHUNK_TOO_LARGE'
                    );
                }

                $staged = fwrite($stageFp, $buffer);
                if ($staged === false || $staged !== $len) {
                    throw new HttpException(500, 'Failed to stage chunk bytes', 'STORAGE_WRITE_FAILED');
                }

                hash_update($hashCtx, $buffer);
                $bytesStaged += $staged;
            }

            if ($bytesStaged !== $expectedSize) {
                throw new HttpException(
                    400,
                    sprintf('Chunk size mismatch: expected %d bytes, received %d bytes', $expectedSize, $bytesStaged),
                    'CHUNK_SIZE_MISMATCH',
                    ['expected' => $expectedSize, 'received' => $bytesStaged]
                );
            }

            $checksum = hash_final($hashCtx);
            if ($expectedChecksum !== null && !hash_equals(strtolower($expectedChecksum), $checksum)) {
                throw new HttpException(
                    400,
                    'Chunk checksum mismatch',
                    'CHECKSUM_MISMATCH',
                    ['expected' => strtolower($expectedChecksum), 'actual' => $checksum]
                );
            }

            // Phase 2: Copy verified staging bytes to the exact offset in .part (still bounded 64 KiB)
            rewind($stageFp);
            $partPath = $this->getPartPath($uploadId);
            $fp = @fopen($partPath, 'c+b');
            if ($fp === false) {
                throw new HttpException(500, 'Failed to open upload target file', 'STORAGE_OPEN_FAILED');
            }

            try {
                if (fseek($fp, $offset, SEEK_SET) !== 0) {
                    throw new HttpException(500, 'Failed to seek to chunk offset', 'STORAGE_SEEK_FAILED');
                }

                $bytesWritten = 0;
                while (!feof($stageFp)) {
                    $buf = fread($stageFp, Config::STREAM_READ_BYTES);
                    if ($buf === false) {
                        throw new HttpException(500, 'Failed to read staged chunk bytes', 'STORAGE_READ_FAILED');
                    }
                    if ($buf === '') {
                        break;
                    }
                    $len = strlen($buf);
                    $written = fwrite($fp, $buf);
                    if ($written === false || $written !== $len) {
                        throw new HttpException(500, 'Failed to write chunk bytes to storage', 'STORAGE_WRITE_FAILED');
                    }
                    $bytesWritten += $written;
                }

                if ($bytesWritten !== $expectedSize) {
                    throw new HttpException(500, 'Incomplete chunk write to storage', 'STORAGE_WRITE_FAILED');
                }

                // Flush PHP buffer and sync file contents to OS/disk before DB commit
                fflush($fp);
                if (function_exists('fsync')) {
                    @fsync($fp);
                }

                return [
                    'bytes_written' => $bytesWritten,
                    'checksum' => $checksum,
                ];
            } finally {
                @fclose($fp);
            }
        } finally {
            @fclose($stageFp);
        }
    }

    /**
     * Reads an existing byte range from the .part file and computes its SHA-256 hash
     * using bounded reads (used for crash-window verification and idempotency checks).
     */
    public function hashChunkOnDisk(string $uploadId, int $offset, int $length): ?string
    {
        $partPath = $this->getPartPath($uploadId);
        if (!is_file($partPath)) {
            return null;
        }
        $fileSize = @filesize($partPath);
        if ($fileSize === false || $fileSize < $offset + $length) {
            return null;
        }

        $fp = @fopen($partPath, 'rb');
        if ($fp === false) {
            return null;
        }

        try {
            if (fseek($fp, $offset, SEEK_SET) !== 0) {
                return null;
            }
            $ctx = hash_init('sha256');
            $remaining = $length;
            while ($remaining > 0 && !feof($fp)) {
                $toRead = min(Config::STREAM_READ_BYTES, $remaining);
                $buf = fread($fp, $toRead);
                if ($buf === false || $buf === '') {
                    return null;
                }
                hash_update($ctx, $buf);
                $remaining -= strlen($buf);
            }
            return $remaining === 0 ? hash_final($ctx) : null;
        } finally {
            @fclose($fp);
        }
    }

    public function getFileSize(string $path): int
    {
        clearstatcache(true, $path);
        $size = @filesize($path);
        return $size === false ? -1 : (int) $size;
    }

    public function computeFileSha256(string $path): string
    {
        $hash = @hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException("Failed to compute SHA-256 hash for file: {$path}");
        }
        return strtolower($hash);
    }

    public function movePartToCompleted(string $uploadId): string
    {
        $partPath = $this->getPartPath($uploadId);
        $completedPath = $this->getCompletedPath($uploadId);
        if (!is_file($partPath)) {
            throw new RuntimeException("Temporary upload file missing: {$partPath}");
        }
        if (!@rename($partPath, $completedPath)) {
            throw new RuntimeException("Failed to atomically move upload to completed storage");
        }
        $lockPath = $this->getLockPath($uploadId);
        if (is_file($lockPath)) {
            @unlink($lockPath);
        }
        return $completedPath;
    }

    public function deleteUploadFiles(string $uploadId): void
    {
        foreach ([$this->getPartPath($uploadId), $this->getLockPath($uploadId), $this->getCompletedPath($uploadId)] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * Deletes orphaned .part / .lock files in tmp/ that have no active DB row and are older than retentionHours.
     *
     * @param string[] $activeIds
     * @return string[] removed filenames
     */
    public function cleanupOrphanedTempFiles(array $activeIds, int $retentionHours): array
    {
        $this->ensureDirectories();
        $activeSet = array_flip($activeIds);
        $cutoff = time() - ($retentionHours * 3600);
        $removed = [];

        $entries = @scandir($this->config->tmpPath);
        if ($entries === false) {
            return [];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === '.gitkeep') {
                continue;
            }
            if (!preg_match('/^([0-9a-f\-]{36})\.(part|lock)$/', $entry, $m)) {
                continue;
            }
            $id = $m[1];
            if (isset($activeSet[$id])) {
                continue;
            }
            $fullPath = $this->config->tmpPath . DIRECTORY_SEPARATOR . $entry;
            $mtime = @filemtime($fullPath);
            if ($mtime !== false && $mtime < $cutoff) {
                if (@unlink($fullPath)) {
                    $removed[] = $entry;
                }
            }
        }

        return $removed;
    }

    private function assertSafeId(string $uploadId): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uploadId)) {
            throw new HttpException(400, 'Unsafe upload identifier', 'INVALID_UUID');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Support\HttpException;

final class ValidationService
{
    private const ALLOWED_EXTENSIONS = ['zip'];
    private const ALLOWED_MIME_TYPES = [
        'application/zip',
        'application/x-zip-compressed',
        'application/x-zip',
        'multipart/x-zip',
        'application/octet-stream', // Some browsers report octet-stream for .zip
        '',
    ];

    public function __construct(private readonly Config $config)
    {
    }

    public function validateUuid(string $id, string $field = 'upload_id'): string
    {
        $id = strtolower(trim($id));
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id)) {
            throw new HttpException(400, "Invalid {$field}: must be a valid UUID v4", 'INVALID_UUID');
        }
        return $id;
    }

    public function sanitizeFilename(string $filename): string
    {
        // Strip null bytes and control characters
        $clean = str_replace("\0", '', $filename);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $clean) ?? '';
        // Strip directory traversal components by keeping only basename across both slash styles
        $clean = str_replace('\\', '/', $clean);
        $clean = basename($clean);
        $clean = trim($clean, " .\t\n\r\0\x0B");

        if ($clean === '' || $clean === '.' || $clean === '..') {
            throw new HttpException(400, 'Invalid filename', 'INVALID_FILENAME');
        }

        // Replace potentially unsafe characters for filesystem/display safety
        $clean = preg_replace('/[^a-zA-Z0-9._\-() ]+/', '_', $clean) ?? $clean;
        $clean = preg_replace('/_{2,}/', '_', $clean) ?? $clean;

        if (strlen($clean) > 255) {
            $ext = pathinfo($clean, PATHINFO_EXTENSION);
            $base = pathinfo($clean, PATHINFO_FILENAME);
            $clean = substr($base, 0, 250 - strlen($ext)) . '.' . $ext;
        }

        $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new HttpException(
                400,
                'Only .zip files are allowed',
                'INVALID_FILE_TYPE',
                ['extension' => $ext]
            );
        }

        return $clean;
    }

    public function validateMimeType(?string $mimeType): string
    {
        $mime = strtolower(trim((string) $mimeType));
        if (!in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw new HttpException(
                400,
                'Unsupported MIME type for ZIP upload',
                'INVALID_MIME_TYPE',
                ['mime_type' => $mime]
            );
        }
        return $mime === '' ? 'application/zip' : $mime;
    }

    public function validateSha256(string $hash, string $field = 'checksum'): string
    {
        $hash = strtolower(trim($hash));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new HttpException(400, "Invalid {$field}: must be a 64-character hex SHA-256 digest", 'INVALID_HASH');
        }
        return $hash;
    }

    public function validateTotalSize(mixed $totalSize): int
    {
        if (is_bool($totalSize) || is_float($totalSize)) {
            throw new HttpException(400, 'total_size must be a positive integer', 'INVALID_TOTAL_SIZE');
        }
        if (is_string($totalSize)) {
            $trimmed = trim($totalSize);
            if ($trimmed === '' || !preg_match('/^\d+$/', $trimmed)) {
                throw new HttpException(400, 'total_size must be a positive integer', 'INVALID_TOTAL_SIZE');
            }
            $size = (int) $trimmed;
        } elseif (is_int($totalSize)) {
            $size = $totalSize;
        } else {
            throw new HttpException(400, 'total_size must be a positive integer', 'INVALID_TOTAL_SIZE');
        }

        if ($size <= 0) {
            throw new HttpException(400, 'total_size must be greater than zero', 'INVALID_TOTAL_SIZE');
        }
        if ($size > $this->config->maxFileSizeBytes) {
            throw new HttpException(
                413,
                sprintf('File size exceeds maximum allowed limit (%d bytes)', $this->config->maxFileSizeBytes),
                'FILE_TOO_LARGE'
            );
        }
        return $size;
    }

    public function validateDeclaredChunkSize(?string $rawDeclaredSize, int $expectedSize): void
    {
        if ($rawDeclaredSize === null || trim($rawDeclaredSize) === '') {
            return;
        }
        $trimmed = trim($rawDeclaredSize);
        if (!preg_match('/^\d+$/', $trimmed)) {
            throw new HttpException(400, 'Invalid X-Chunk-Size header: must be a positive integer', 'INVALID_CHUNK_SIZE');
        }
        $declared = (int) $trimmed;
        if ($declared !== $expectedSize) {
            throw new HttpException(
                400,
                sprintf('Declared chunk size mismatch: expected %d bytes, got %d bytes', $expectedSize, $declared),
                'CHUNK_SIZE_MISMATCH',
                ['expected' => $expectedSize, 'declared' => $declared]
            );
        }
    }

    public function validateChunkIndex(mixed $chunkIndex, int $totalChunks): int
    {
        if ($chunkIndex === null || $chunkIndex === '' || !preg_match('/^\d+$/', (string) $chunkIndex)) {
            throw new HttpException(400, 'Invalid chunk_index: must be a non-negative integer', 'INVALID_CHUNK_INDEX');
        }
        $index = (int) $chunkIndex;
        if ($index < 0 || $index >= $totalChunks) {
            throw new HttpException(
                400,
                sprintf('chunk_index %d is out of range [0, %d]', $index, $totalChunks - 1),
                'CHUNK_INDEX_OUT_OF_RANGE'
            );
        }
        return $index;
    }

    public function expectedChunkSize(int $totalSize, int $chunkSize, int $chunkIndex, int $totalChunks): int
    {
        if ($chunkIndex < $totalChunks - 1) {
            return $chunkSize;
        }
        $remainder = $totalSize - ($chunkIndex * $chunkSize);
        return max(0, $remainder);
    }

    public function validateFingerprintMode(?string $mode): string
    {
        $allowed = ['full-sha256', 'sampled-v1'];
        $clean = trim((string) $mode);
        if ($clean === '') {
            return 'sampled-v1';
        }
        if (!in_array($clean, $allowed, true)) {
            throw new HttpException(400, 'Unsupported fingerprint_mode', 'INVALID_FINGERPRINT_MODE');
        }
        return $clean;
    }
}

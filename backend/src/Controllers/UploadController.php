<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Config;
use App\Config\Database;
use App\Services\UploadService;
use App\Support\HttpException;
use App\Support\JsonResponse;
use PDO;

final class UploadController
{
    public function __construct(
        private readonly Config $config,
        private readonly PDO $pdo,
        private readonly UploadService $uploadService
    ) {
    }

    public function health(): void
    {
        $dbOk = Database::ping($this->pdo);
        $storageWritable = is_dir($this->config->tmpPath) && is_writable($this->config->tmpPath);
        $zipLoaded = class_exists(\ZipArchive::class);
        $ok = $dbOk && $storageWritable && $zipLoaded;

        JsonResponse::success([
            'status' => $ok ? 'ok' : 'degraded',
            'checks' => [
                'database' => $dbOk,
                'storage_writable' => $storageWritable,
                'zip_extension' => $zipLoaded,
            ],
            'config' => [
                'chunk_size_bytes' => $this->config->chunkSize,
                'max_file_size_bytes' => $this->config->maxFileSizeBytes,
                'retention_hours' => $this->config->retentionHours,
                'env' => $this->config->appEnv,
                'failure_simulation_rate' => $this->config->devFailureSimulationRate,
                'auth_enabled' => $this->config->apiKey !== null,
            ],
        ], $ok ? 200 : 503);
    }

    public function handshake(): void
    {
        $this->requireAuthIfConfigured();
        $payload = $this->readJsonBody();
        $result = $this->uploadService->handshake($payload);
        JsonResponse::success($result, $result['resumed'] ? 200 : 201);
    }

    public function uploadChunk(): void
    {
        $this->requireAuthIfConfigured();

        $uploadId = $this->headerOrQuery('X-Upload-Id', 'upload_id');
        $chunkIndex = $this->headerOrQuery('X-Chunk-Index', 'chunk_index');
        $checksum = $this->headerOrQuery('X-Chunk-Checksum', 'checksum', required: false);
        $declaredSize = $this->getHeader('X-Chunk-Size');
        $forceSim = $this->getHeader('X-Simulate-Failure') === '1';

        $input = @fopen('php://input', 'rb');
        if ($input === false) {
            throw new HttpException(500, 'Failed to open php://input stream', 'INPUT_STREAM_ERROR');
        }

        try {
            $result = $this->uploadService->uploadChunk(
                $uploadId,
                $chunkIndex,
                $checksum !== '' ? $checksum : null,
                $input,
                $forceSim,
                $declaredSize
            );
        } finally {
            @fclose($input);
        }

        JsonResponse::success($result, 200);
    }

    public function status(array $params): void
    {
        $this->requireAuthIfConfigured();
        $result = $this->uploadService->getStatus((string) ($params['id'] ?? ''));
        JsonResponse::success($result, 200);
    }

    public function finalize(array $params): void
    {
        $this->requireAuthIfConfigured();
        $rawBody = file_get_contents('php://input');
        $payload = [];
        if (is_string($rawBody) && trim($rawBody) !== '') {
            if (strlen($rawBody) > 65536) {
                throw new HttpException(413, 'JSON metadata body too large', 'PAYLOAD_TOO_LARGE');
            }
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                throw new HttpException(400, 'Request body must be valid JSON object', 'INVALID_JSON');
            }
            $payload = $decoded;
        }
        $expectedHash = isset($payload['expected_hash']) ? (string) $payload['expected_hash'] : null;
        $result = $this->uploadService->finalize((string) ($params['id'] ?? ''), $expectedHash);
        JsonResponse::success($result, 200);
    }

    public function delete(array $params): void
    {
        $this->requireAuthIfConfigured();
        $result = $this->uploadService->delete((string) ($params['id'] ?? ''));
        JsonResponse::success($result, 200);
    }

    private function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if (!is_string($raw) || trim($raw) === '') {
            throw new HttpException(400, 'Request body must be valid JSON', 'INVALID_JSON');
        }
        if (strlen($raw) > 65536) {
            throw new HttpException(413, 'JSON metadata body too large', 'PAYLOAD_TOO_LARGE');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new HttpException(400, 'Request body must be a JSON object', 'INVALID_JSON');
        }
        return $decoded;
    }

    private function headerOrQuery(string $headerName, string $queryKey, bool $required = true): string
    {
        $value = $this->getHeader($headerName);
        if ($value === null || $value === '') {
            $value = isset($_GET[$queryKey]) ? (string) $_GET[$queryKey] : '';
        }
        if ($required && trim($value) === '') {
            throw new HttpException(
                400,
                sprintf('Missing required parameter: %s (or header %s)', $queryKey, $headerName),
                'MISSING_PARAMETER'
            );
        }
        return trim($value);
    }

    private function getHeader(string $name): ?string
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$serverKey])) {
            return (string) $_SERVER[$serverKey];
        }
        return null;
    }

    private function requireAuthIfConfigured(): void
    {
        if ($this->config->apiKey === null) {
            return;
        }

        $provided = $this->getHeader('X-API-Key');
        if ($provided === null || $provided === '') {
            $auth = $this->getHeader('Authorization') ?? '';
            if (str_starts_with($auth, 'Bearer ')) {
                $provided = substr($auth, 7);
            }
        }

        if ($provided === null || !hash_equals($this->config->apiKey, trim($provided))) {
            throw new HttpException(401, 'Unauthorized: invalid or missing API credentials', 'UNAUTHORIZED');
        }
    }
}

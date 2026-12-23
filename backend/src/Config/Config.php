<?php

declare(strict_types=1);

namespace App\Config;

final class Config
{
    public const DEFAULT_CHUNK_SIZE = 5242880; // Exact 5 MiB (5 * 1024 * 1024)
    public const STREAM_READ_BYTES = 65536;    // 64 KiB bounded read buffer

    public readonly string $appEnv;
    public readonly string $dbDsn;
    public readonly string $dbUser;
    public readonly string $dbPass;
    public readonly string $storagePath;
    public readonly string $tmpPath;
    public readonly string $completedPath;
    public readonly int $chunkSize;
    public readonly int $maxFileSizeBytes;
    public readonly int $retentionHours;
    public readonly int $processingStaleSeconds;
    public readonly string $corsAllowedOrigins;
    public readonly ?string $apiKey;
    public readonly float $devFailureSimulationRate;
    public readonly int $zipMaxEntries;
    public readonly int $zipMaxUncompressedBytes;
    public readonly float $zipMaxCompressionRatio;
    public readonly int $zipMaxPreviewEntries;
    public readonly string $logPath;

    public function __construct(?array $overrides = null)
    {
        $env = $overrides ?? $_ENV + $_SERVER;
        $get = static function (string $key, mixed $default = null) use ($env): mixed {
            if (array_key_exists($key, $env) && $env[$key] !== '') {
                return $env[$key];
            }
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return $val;
            }
            return $default;
        };

        $this->appEnv = (string) $get('APP_ENV', 'production');

        $host = (string) $get('DB_HOST', 'mysql');
        $port = (string) $get('DB_PORT', '3306');
        $name = (string) $get('DB_NAME', 'zip_uploader');
        $this->dbDsn = (string) $get(
            'DB_DSN',
            sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name)
        );
        $this->dbUser = (string) $get('DB_USER', 'zipuser');
        $this->dbPass = (string) $get('DB_PASS', 'zipsecret');

        $defaultStorage = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'storage';
        $this->storagePath = rtrim((string) $get('STORAGE_PATH', $defaultStorage), '/\\');
        $this->tmpPath = $this->storagePath . DIRECTORY_SEPARATOR . 'tmp';
        $this->completedPath = $this->storagePath . DIRECTORY_SEPARATOR . 'completed';

        $this->chunkSize = (int) $get('CHUNK_SIZE_BYTES', self::DEFAULT_CHUNK_SIZE);
        // Default 10 GiB max file size
        $this->maxFileSizeBytes = (int) $get('MAX_FILE_SIZE_BYTES', 10737418240);
        $this->retentionHours = max(1, (int) $get('RETENTION_HOURS', 24));
        $this->processingStaleSeconds = max(30, (int) $get('PROCESSING_STALE_SECONDS', 300));
        $this->corsAllowedOrigins = (string) $get('CORS_ALLOWED_ORIGINS', '*');

        $apiKeyRaw = $get('API_KEY', null);
        $this->apiKey = is_string($apiKeyRaw) && $apiKeyRaw !== '' ? $apiKeyRaw : null;

        $simRate = (float) $get('DEV_FAILURE_SIMULATION_RATE', 0.0);
        // Never allow failure simulation outside development/testing
        if (!in_array($this->appEnv, ['development', 'testing', 'dev', 'local'], true)) {
            $simRate = 0.0;
        }
        $this->devFailureSimulationRate = max(0.0, min(1.0, $simRate));

        $this->zipMaxEntries = max(1, (int) $get('ZIP_MAX_ENTRIES', 50000));
        // Default 50 GiB max total declared uncompressed size
        $this->zipMaxUncompressedBytes = max(1, (int) $get('ZIP_MAX_UNCOMPRESSED_BYTES', 53687091200));
        $this->zipMaxCompressionRatio = max(1.0, (float) $get('ZIP_MAX_COMPRESSION_RATIO', 100.0));
        $this->zipMaxPreviewEntries = max(1, (int) $get('ZIP_MAX_PREVIEW_ENTRIES', 200));

        $this->logPath = (string) $get('LOG_PATH', 'php://stderr');
    }

    public function isDevelopment(): bool
    {
        return in_array($this->appEnv, ['development', 'testing', 'dev', 'local'], true);
    }
}

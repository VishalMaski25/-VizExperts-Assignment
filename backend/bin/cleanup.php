<?php

declare(strict_types=1);

// CLI cleanup script for expired incomplete uploads and orphaned temporary files.
// Run manually or via cron: php /var/www/html/bin/cleanup.php [--retention-hours=24]

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use App\Config\Config;
use App\Config\Database;
use App\Repositories\ChunkRepository;
use App\Repositories\UploadRepository;
use App\Services\StorageService;
use App\Services\UploadService;
use App\Services\ValidationService;
use App\Services\ZipInspectorService;
use App\Support\Logger;

$retentionOverride = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--retention-hours=')) {
        $val = (int) substr($arg, strlen('--retention-hours='));
        if ($val > 0) {
            $retentionOverride = $val;
        }
    }
}

$config = new Config();
$logger = new Logger($config->logPath);
$pdo = Database::connection($config);

$service = new UploadService(
    $config,
    $pdo,
    new UploadRepository($pdo),
    new ChunkRepository($pdo),
    new StorageService($config),
    new ZipInspectorService($config),
    new ValidationService($config),
    $logger
);

$result = $service->cleanupExpired($retentionOverride);
echo json_encode([
    'success' => true,
    'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    'data' => $result,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;

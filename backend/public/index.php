<?php

declare(strict_types=1);

// Standalone PSR-4 autoloader for App\ namespace (no Composer required at runtime)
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
use App\Controllers\UploadController;
use App\Repositories\ChunkRepository;
use App\Repositories\UploadRepository;
use App\Services\StorageService;
use App\Services\UploadService;
use App\Services\ValidationService;
use App\Services\ZipInspectorService;
use App\Support\Cors;
use App\Support\HttpException;
use App\Support\JsonResponse;
use App\Support\Logger;
use App\Support\Router;

$config = new Config();
$logger = new Logger($config->logPath);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
Cors::apply($config, $origin);

$requestId = bin2hex(random_bytes(8));
if (!headers_sent()) {
    header('X-Request-Id: ' . $requestId);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

try {
    $pdo = Database::connection($config);
    $uploadRepo = new UploadRepository($pdo);
    $chunkRepo = new ChunkRepository($pdo);
    $storage = new StorageService($config);
    $zipInspector = new ZipInspectorService($config);
    $validator = new ValidationService($config);

    $uploadService = new UploadService(
        $config,
        $pdo,
        $uploadRepo,
        $chunkRepo,
        $storage,
        $zipInspector,
        $validator,
        $logger
    );

    $controller = new UploadController($config, $pdo, $uploadService);

    $router = new Router();
    $router->get('/api/health', static fn () => $controller->health());
    $router->post('/api/uploads/handshake', static fn () => $controller->handshake());
    $router->post('/api/uploads/chunk', static fn () => $controller->uploadChunk());
    $router->get('/api/uploads/{id}/status', static fn (array $p) => $controller->status($p));
    $router->post('/api/uploads/{id}/finalize', static fn (array $p) => $controller->finalize($p));
    $router->delete('/api/uploads/{id}', static fn (array $p) => $controller->delete($p));

    $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($requestUri, PHP_URL_PATH) ?: '/';
    $router->dispatch($method, $path);
} catch (HttpException $e) {
    $headers = [];
    if ($e->statusCode === 503) {
        $headers['Retry-After'] = '1';
    }
    JsonResponse::error($e->getMessage(), $e->statusCode, $e->errorCode, $e->details, $headers);
} catch (\Throwable $e) {
    $logger->error('Unhandled server exception', [
        'request_id' => $requestId,
        'type' => $e::class,
        'message' => $e->getMessage(),
    ]);
    $message = $config->isDevelopment() ? $e->getMessage() : 'An unexpected internal server error occurred';
    JsonResponse::error($message, 500, 'INTERNAL_SERVER_ERROR', ['request_id' => $requestId]);
}

<?php

declare(strict_types=1);

namespace App\Support;

use App\Config\Config;

final class Cors
{
    public static function apply(Config $config, string $requestOrigin = ''): void
    {
        if (headers_sent()) {
            return;
        }

        $allowed = trim($config->corsAllowedOrigins);
        if ($allowed === '*') {
            header('Access-Control-Allow-Origin: *');
        } else {
            $origins = array_filter(array_map('trim', explode(',', $allowed)));
            if ($requestOrigin !== '' && in_array($requestOrigin, $origins, true)) {
                header('Access-Control-Allow-Origin: ' . $requestOrigin);
                header('Vary: Origin');
            }
        }

        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Key, X-Upload-Id, X-Chunk-Index, X-Chunk-Checksum, X-Chunk-Size, X-Simulate-Failure');
        header('Access-Control-Expose-Headers: X-Request-Id, Retry-After');
        header('Access-Control-Max-Age: 86400');
    }
}

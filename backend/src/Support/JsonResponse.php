<?php

declare(strict_types=1);

namespace App\Support;

final class JsonResponse
{
    public static function send(array $payload, int $statusCode = 200, array $headers = []): void
    {
        if (!headers_sent()) {
            http_response_code($statusCode);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('X-Frame-Options: DENY');
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: no-store');

            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function success(array $data, int $statusCode = 200, array $headers = []): void
    {
        self::send([
            'success' => true,
            'data' => $data,
        ], $statusCode, $headers);
    }

    public static function error(
        string $message,
        int $statusCode = 400,
        string $errorCode = 'ERROR',
        array $details = [],
        array $headers = []
    ): void {
        $error = [
            'code' => $errorCode,
            'message' => $message,
        ];
        if ($details !== []) {
            $error['details'] = $details;
        }

        self::send([
            'success' => false,
            'error' => $error,
        ], $statusCode, $headers);
    }
}

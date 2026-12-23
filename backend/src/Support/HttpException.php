<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

class HttpException extends RuntimeException
{
    public function __construct(
        public readonly int $statusCode,
        string $message,
        public readonly string $errorCode = 'REQUEST_ERROR',
        public readonly array $details = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, $statusCode, $previous);
    }
}

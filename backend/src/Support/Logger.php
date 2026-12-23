<?php

declare(strict_types=1);

namespace App\Support;

final class Logger
{
    public function __construct(private readonly string $logPath = 'php://stderr')
    {
    }

    public function info(string $message, array $context = []): void
    {
        $this->log('INFO', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log('WARNING', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log('ERROR', $message, $context);
    }

    private function log(string $level, string $message, array $context): void
    {
        $entry = [
            'ts' => gmdate('Y-m-d\TH:i:s.v\Z'),
            'level' => $level,
            'message' => $message,
        ];
        if ($context !== []) {
            $entry['context'] = $context;
        }

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;

        if ($this->logPath === 'php://stderr' || $this->logPath === 'php://stdout') {
            $fp = @fopen($this->logPath, 'ab');
            if ($fp !== false) {
                @fwrite($fp, $line);
                @fclose($fp);
            }
            return;
        }

        $dir = dirname($this->logPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->logPath, $line, FILE_APPEND | LOCK_EX);
    }
}

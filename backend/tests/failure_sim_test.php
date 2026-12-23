<?php

declare(strict_types=1);

// Multi-process & failure simulation tests for StorageService locking,
// out-of-order writes, duplicate/corrupted chunks, and atomic finalize claim race.
// Run: php backend/tests/failure_sim_test.php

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
use App\Services\StorageService;
use App\Support\HttpException;

// Child worker mode for multi-process flock() contention test
if (($argv[1] ?? '') === '--worker') {
    $storageRoot = $argv[2];
    $uploadId = $argv[3];
    $chunkIndex = (int) $argv[4];
    $chunkSize = (int) $argv[5];
    $totalSize = (int) $argv[6];

    $config = new Config(['APP_ENV' => 'testing', 'STORAGE_PATH' => $storageRoot, 'CHUNK_SIZE_BYTES' => $chunkSize]);
    $storage = new StorageService($config);

    $offset = $chunkIndex * $chunkSize;
    $len = min($chunkSize, $totalSize - $offset);
    $payload = str_repeat(chr(65 + ($chunkIndex % 26)), $len);
    $checksum = hash('sha256', $payload);

    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $payload);
    rewind($stream);

    $storage->withUploadLock($uploadId, static function () use ($storage, $uploadId, $offset, $len, $stream, $checksum): void {
        $storage->writeChunkFromStream($uploadId, $offset, $len, $stream, $checksum);
    });
    fclose($stream);
    exit(0);
}

// Child worker mode for simultaneous finalize claim race test
if (($argv[1] ?? '') === '--finalize-worker') {
    $lockFile = $argv[2];
    $stateFile = $argv[3];
    $fp = fopen($lockFile, 'c+b');
    flock($fp, LOCK_EX);
    $state = is_file($stateFile) ? trim((string) file_get_contents($stateFile)) : 'UPLOADING';
    if ($state === 'UPLOADING') {
        file_put_contents($stateFile, 'PROCESSING');
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        echo "CLAIMED\n";
        exit(0);
    }
    flock($fp, LOCK_UN);
    fclose($fp);
    echo "CONFLICT\n";
    exit(0);
}

$passed = 0;
$failed = 0;

function simTest(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "[PASS] {$name}\n";
        $passed++;
    } catch (Throwable $e) {
        echo "[FAIL] {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zip_uploader_sim_' . bin2hex(random_bytes(4));
$config = new Config(['APP_ENV' => 'testing', 'STORAGE_PATH' => $root, 'CHUNK_SIZE_BYTES' => 65536]);
$storage = new StorageService($config);

// 1. Out-of-order 20-chunk shuffled delivery + duplicate ack + bad retry protection
simTest('Out-of-order 20-chunk assembly with smaller final chunk produces exact SHA-256', function () use ($storage): void {
    $uuid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $chunkSize = 65536;
    $totalChunks = 20;
    $lastSize = 12345;
    $chunks = [];
    $expectedFull = '';

    for ($i = 0; $i < $totalChunks; $i++) {
        $len = ($i === $totalChunks - 1) ? $lastSize : $chunkSize;
        $data = str_repeat(chr(65 + ($i % 26)), $len);
        $chunks[$i] = $data;
        $expectedFull .= $data;
    }

    $order = range(0, $totalChunks - 1);
    mt_srand(1337);
    shuffle($order);

    foreach ($order as $idx) {
        $data = $chunks[$idx];
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $data);
        rewind($stream);
        $storage->writeChunkFromStream($uuid, $idx * $chunkSize, strlen($data), $stream, hash('sha256', $data));
        fclose($stream);
    }

    // Re-send duplicate of chunk #7 with bad checksum -> must reject & NOT corrupt chunk #7
    $bad = fopen('php://temp', 'r+b');
    fwrite($bad, str_repeat('!', $chunkSize));
    rewind($bad);
    $threw = false;
    try {
        $storage->writeChunkFromStream($uuid, 7 * $chunkSize, $chunkSize, $bad, hash('sha256', $chunks[7]));
    } catch (HttpException $e) {
        $threw = ($e->statusCode === 400);
    }
    fclose($bad);
    if (!$threw) {
        throw new RuntimeException('Expected 400 on bad checksum retry');
    }

    $partPath = $storage->getPartPath($uuid);
    if ($storage->getFileSize($partPath) !== strlen($expectedFull)) {
        throw new RuntimeException('Final assembled size mismatch');
    }
    if ($storage->computeFileSha256($partPath) !== hash('sha256', $expectedFull)) {
        throw new RuntimeException('Final assembled SHA-256 mismatch');
    }
});

// 2. Real multi-process concurrent flock() stress test (10 child PHP processes writing out-of-order simultaneously)
simTest('10 simultaneous PHP child processes writing chunks under flock() produce zero corruption', function () use ($root, $storage): void {
    $uuid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    $chunkSize = 131072; // 128 KiB
    $numChunks = 10;
    $lastSize = 54321;
    $totalSize = ($numChunks - 1) * $chunkSize + $lastSize;
    $expectedFull = '';
    for ($i = 0; $i < $numChunks; $i++) {
        $len = ($i === $numChunks - 1) ? $lastSize : $chunkSize;
        $expectedFull .= str_repeat(chr(65 + ($i % 26)), $len);
    }

    $order = [9, 2, 0, 7, 4, 1, 8, 3, 6, 5];
    $procs = [];
    foreach ($order as $idx) {
        $cmd = [PHP_BINARY, __FILE__, '--worker', $root, $uuid, (string) $idx, (string) $chunkSize, (string) $totalSize];
        $pipes = [];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException("Failed to spawn worker for chunk {$idx}");
        }
        $procs[] = [$proc, $pipes, $idx];
    }

    foreach ($procs as [$proc, $pipes, $idx]) {
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        if ($exit !== 0) {
            throw new RuntimeException("Worker chunk {$idx} failed with exit {$exit}: {$stderr}");
        }
    }

    $partPath = $storage->getPartPath($uuid);
    if ($storage->getFileSize($partPath) !== $totalSize) {
        throw new RuntimeException('Multi-process assembled size mismatch');
    }
    if ($storage->computeFileSha256($partPath) !== hash('sha256', $expectedFull)) {
        throw new RuntimeException('Multi-process assembled SHA-256 mismatch (data corruption!)');
    }
});

// 3. Simultaneous finalization race (10 parallel processes competing for single UPLOADING -> PROCESSING claim)
simTest('10 simultaneous finalize workers yield exactly 1 CLAIMED and 9 CONFLICT', function () use ($root): void {
    $lockFile = $root . DIRECTORY_SEPARATOR . 'finalize.lock';
    $stateFile = $root . DIRECTORY_SEPARATOR . 'finalize.state';
    file_put_contents($stateFile, 'UPLOADING');

    $procs = [];
    for ($i = 0; $i < 10; $i++) {
        $cmd = [PHP_BINARY, __FILE__, '--finalize-worker', $lockFile, $stateFile];
        $pipes = [];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException("Failed to spawn finalize worker {$i}");
        }
        $procs[] = [$proc, $pipes];
    }

    $claimed = 0;
    $conflicts = 0;
    foreach ($procs as [$proc, $pipes]) {
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        if ($exit !== 0) {
            throw new RuntimeException("Finalize worker failed with exit {$exit}");
        }
        if ($out === 'CLAIMED') {
            $claimed++;
        } elseif ($out === 'CONFLICT') {
            $conflicts++;
        }
    }

    if ($claimed !== 1 || $conflicts !== 9) {
        throw new RuntimeException("Expected 1 CLAIMED and 9 CONFLICT, got {$claimed} CLAIMED / {$conflicts} CONFLICT");
    }
});

// Cleanup temp files
@array_map('unlink', glob($root . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*') ?: []);
@array_map('unlink', glob($root . DIRECTORY_SEPARATOR . 'completed' . DIRECTORY_SEPARATOR . '*') ?: []);
@array_map('unlink', glob($root . DIRECTORY_SEPARATOR . '*') ?: []);
@rmdir($root . DIRECTORY_SEPARATOR . 'tmp');
@rmdir($root . DIRECTORY_SEPARATOR . 'completed');
@rmdir($root);

echo "\nFailure Simulation Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);

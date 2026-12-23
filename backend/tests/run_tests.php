<?php

declare(strict_types=1);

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
use App\Services\ValidationService;
use App\Services\ZipInspectorService;
use App\Support\HttpException;

$passed = 0;
$failed = 0;
$skipped = 0;

function runTest(string $name, callable $fn): void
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

function skipTest(string $name, string $reason): void
{
    global $skipped;
    echo "[SKIP] {$name} ({$reason})\n";
    $skipped++;
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            ($msg !== '' ? "{$msg}: " : '') .
            'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assertThrowsHttp(int $status, callable $fn, string $msg = ''): void
{
    try {
        $fn();
    } catch (HttpException $e) {
        assertSame($status, $e->statusCode, $msg);
        return;
    }
    throw new RuntimeException(($msg !== '' ? "{$msg}: " : '') . "expected HttpException({$status})");
}

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'zip_uploader_test_' . bin2hex(random_bytes(4));
$config = new Config([
    'APP_ENV' => 'testing',
    'STORAGE_PATH' => $tmpRoot,
    'CHUNK_SIZE_BYTES' => 1024,
    'MAX_FILE_SIZE_BYTES' => 1024 * 1024,
    'DEV_FAILURE_SIMULATION_RATE' => 0.0,
]);

$validator = new ValidationService($config);
$storage = new StorageService($config);
$uuid = '550e8400-e29b-41d4-a716-446655440000';

// Helper to create an in-memory stream from bytes
function memStream(string $bytes)
{
    $fp = fopen('php://temp', 'r+b');
    fwrite($fp, $bytes);
    rewind($fp);
    return $fp;
}

// 1. Validation tests
runTest('ValidationService accepts valid UUID v4 and rejects invalid', function () use ($validator, $uuid): void {
    assertSame($uuid, $validator->validateUuid(strtoupper($uuid)));
    assertThrowsHttp(400, fn () => $validator->validateUuid('../../etc/passwd'));
    assertThrowsHttp(400, fn () => $validator->validateUuid('not-a-uuid'));
});

runTest('ValidationService prevents path traversal and enforces .zip extension', function () use ($validator): void {
    $clean = $validator->sanitizeFilename('../../evil\\..\\backup.zip');
    assertSame('backup.zip', $clean);
    assertThrowsHttp(400, fn () => $validator->sanitizeFilename('payload.exe'));
    assertThrowsHttp(400, fn () => $validator->sanitizeFilename('archive.tar.gz'));
    assertThrowsHttp(400, fn () => $validator->sanitizeFilename('../'));
});

runTest('ValidationService validates chunk index bounds and expected chunk size', function () use ($validator): void {
    assertSame(0, $validator->validateChunkIndex(0, 3));
    assertSame(2, $validator->validateChunkIndex('2', 3));
    assertThrowsHttp(400, fn () => $validator->validateChunkIndex(-1, 3));
    assertThrowsHttp(400, fn () => $validator->validateChunkIndex(3, 3));
    assertThrowsHttp(400, fn () => $validator->validateChunkIndex('abc', 3));

    assertSame(1024, $validator->expectedChunkSize(2500, 1024, 0, 3));
    assertSame(1024, $validator->expectedChunkSize(2500, 1024, 1, 3));
    assertSame(452, $validator->expectedChunkSize(2500, 1024, 2, 3));
});

// 2. Streaming offset-based writes & out-of-order assembly
runTest('StorageService writes chunks out-of-order using offset seeks and computes exact SHA-256', function () use ($storage, $uuid): void {
    $chunk0 = str_repeat('A', 1024);
    $chunk1 = str_repeat('B', 1024);
    $chunk2 = str_repeat('C', 452);
    $full = $chunk0 . $chunk1 . $chunk2;

    // Deliberately deliver chunk 2, then chunk 0, then chunk 1
    $s2 = memStream($chunk2);
    $r2 = $storage->writeChunkFromStream($uuid, 2048, 452, $s2, hash('sha256', $chunk2));
    fclose($s2);
    assertSame(452, $r2['bytes_written']);

    $s0 = memStream($chunk0);
    $r0 = $storage->writeChunkFromStream($uuid, 0, 1024, $s0, hash('sha256', $chunk0));
    fclose($s0);
    assertSame(1024, $r0['bytes_written']);

    $s1 = memStream($chunk1);
    $r1 = $storage->writeChunkFromStream($uuid, 1024, 1024, $s1, hash('sha256', $chunk1));
    fclose($s1);
    assertSame(1024, $r1['bytes_written']);

    $partPath = $storage->getPartPath($uuid);
    assertSame(strlen($full), $storage->getFileSize($partPath));
    assertSame(hash('sha256', $full), $storage->computeFileSha256($partPath));
    assertSame(hash('sha256', $chunk1), $storage->hashChunkOnDisk($uuid, 1024, 1024));
});

runTest('StorageService rejects incorrect chunk checksum and mismatched size', function () use ($storage, $uuid): void {
    $bad = str_repeat('X', 100);
    $s = memStream($bad);
    assertThrowsHttp(400, fn () => $storage->writeChunkFromStream($uuid, 0, 100, $s, str_repeat('0', 64)));
    fclose($s);

    $s2 = memStream($bad);
    assertThrowsHttp(400, fn () => $storage->writeChunkFromStream($uuid, 0, 200, $s2));
    fclose($s2);

    $s3 = memStream(str_repeat('Z', 150));
    assertThrowsHttp(400, fn () => $storage->writeChunkFromStream($uuid, 0, 100, $s3));
    fclose($s3);
});

runTest('ValidationService strictly rejects non-integer total_size and bad X-Chunk-Size', function () use ($validator): void {
    assertSame(1024, $validator->validateTotalSize(1024));
    assertSame(1024, $validator->validateTotalSize('1024'));
    assertThrowsHttp(400, fn () => $validator->validateTotalSize('100.5'));
    assertThrowsHttp(400, fn () => $validator->validateTotalSize(100.5));
    assertThrowsHttp(400, fn () => $validator->validateTotalSize('1e5'));
    assertThrowsHttp(400, fn () => $validator->validateTotalSize(true));
    assertThrowsHttp(400, fn () => $validator->validateTotalSize(0));
    assertThrowsHttp(400, fn () => $validator->validateTotalSize(-5));

    $validator->validateDeclaredChunkSize('1024', 1024);
    $validator->validateDeclaredChunkSize(null, 1024);
    assertThrowsHttp(400, fn () => $validator->validateDeclaredChunkSize('512', 1024));
    assertThrowsHttp(400, fn () => $validator->validateDeclaredChunkSize('abc', 1024));
});

runTest('StorageService staging protects existing valid chunk from bad checksum or truncated retry', function () use ($storage, $uuid): void {
    $good = str_repeat('G', 1024);
    $goodHash = hash('sha256', $good);
    $sGood = memStream($good);
    $storage->writeChunkFromStream($uuid, 0, 1024, $sGood, $goodHash);
    fclose($sGood);

    // Retry with same size but wrong checksum -> must fail AND leave original bytes untouched
    $bad = str_repeat('X', 1024);
    $sBad = memStream($bad);
    assertThrowsHttp(400, fn () => $storage->writeChunkFromStream($uuid, 0, 1024, $sBad, $goodHash));
    fclose($sBad);
    assertSame($goodHash, $storage->hashChunkOnDisk($uuid, 0, 1024), 'Bad checksum retry corrupted existing chunk');

    // Retry with truncated stream -> must fail AND leave original bytes untouched
    $short = str_repeat('T', 300);
    $sShort = memStream($short);
    assertThrowsHttp(400, fn () => $storage->writeChunkFromStream($uuid, 0, 1024, $sShort, $goodHash));
    fclose($sShort);
    assertSame($goodHash, $storage->hashChunkOnDisk($uuid, 0, 1024), 'Truncated retry corrupted existing chunk');
});

runTest('StorageService streams chunks larger than 256 KiB staging RAM threshold cleanly', function () use ($storage): void {
    $largeUuid = '33333333-3333-4333-8333-333333333333';
    $payload = str_repeat('0123456789abcdef', 32768); // 512 KiB (> 256 KiB php://temp maxmemory)
    $expectedHash = hash('sha256', $payload);
    $s = memStream($payload);
    $res = $storage->writeChunkFromStream($largeUuid, 0, strlen($payload), $s, $expectedHash);
    fclose($s);

    assertSame(strlen($payload), $res['bytes_written']);
    assertSame($expectedHash, $res['checksum']);
    assertSame($expectedHash, $storage->computeFileSha256($storage->getPartPath($largeUuid)));
    $storage->deleteUploadFiles($largeUuid);
});

runTest('StorageService advisory flock executes cleanly', function () use ($storage, $uuid): void {
    $val = $storage->withUploadLock($uuid, static fn (): string => 'locked-ok');
    assertSame('locked-ok', $val);
});

runTest('StorageService cleanupOrphanedTempFiles removes old orphans and preserves active uploads', function () use ($storage): void {
    $activeId = '11111111-1111-4111-8111-111111111111';
    $orphanId = '22222222-2222-4222-8222-222222222222';
    $activeFile = $storage->getPartPath($activeId);
    $orphanFile = $storage->getPartPath($orphanId);
    file_put_contents($activeFile, 'active');
    file_put_contents($orphanFile, 'orphan');
    // Backdate both files by 48 hours
    touch($activeFile, time() - 48 * 3600);
    touch($orphanFile, time() - 48 * 3600);

    $removed = $storage->cleanupOrphanedTempFiles([$activeId], 24);
    assertSame(true, is_file($activeFile), 'Active upload must NOT be deleted');
    assertSame(false, is_file($orphanFile), 'Orphaned expired file MUST be deleted');
    assertSame(true, in_array($orphanId . '.part', $removed, true));
});

// 3. ZipInspectorService tests (requires ext-zip)
if (class_exists(ZipArchive::class)) {
    runTest('ZipInspectorService inspects valid archive without extracting and rejects corrupted ZIP', function () use ($config, $tmpRoot): void {
        $inspector = new ZipInspectorService($config);
        $zipPath = $tmpRoot . DIRECTORY_SEPARATOR . 'sample.zip';
        $zip = new ZipArchive();
        assertSame(true, $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('folder/hello.txt', 'hello world');
        $zip->addFromString('readme.md', '# Sample');
        $zip->close();

        $summary = $inspector->inspect($zipPath);
        assertSame(2, $summary['entry_count']);
        assertSame(2, $summary['top_level_count']);
        assertSame(0, $summary['suspicious_path_count']);

        $corruptPath = $tmpRoot . DIRECTORY_SEPARATOR . 'corrupt.zip';
        file_put_contents($corruptPath, 'NOT A VALID ZIP ARCHIVE');
        assertThrowsHttp(422, fn () => $inspector->inspect($corruptPath));
    });
} else {
    skipTest('ZipInspectorService inspects valid/corrupt ZIP', 'ext-zip not enabled in local PHP CLI; runs inside Docker PHP 8.2 image');
}

// Cleanup temporary test directory
$storage->deleteUploadFiles($uuid);
@array_map('unlink', glob($tmpRoot . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . '*') ?: []);
@array_map('unlink', glob($tmpRoot . DIRECTORY_SEPARATOR . 'completed' . DIRECTORY_SEPARATOR . '*') ?: []);
@array_map('unlink', glob($tmpRoot . DIRECTORY_SEPARATOR . '*') ?: []);
@rmdir($tmpRoot . DIRECTORY_SEPARATOR . 'tmp');
@rmdir($tmpRoot . DIRECTORY_SEPARATOR . 'completed');
@rmdir($tmpRoot);

echo "\nSummary: {$passed} passed, {$failed} failed, {$skipped} skipped.\n";
exit($failed > 0 ? 1 : 0);

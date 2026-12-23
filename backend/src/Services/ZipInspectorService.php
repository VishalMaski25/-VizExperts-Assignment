<?php

declare(strict_types=1);

namespace App\Services;

use App\Config\Config;
use App\Support\HttpException;
use ZipArchive;

final class ZipInspectorService
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * Inspects a ZIP archive's central directory WITHOUT extracting any contents.
     * Enforces protections against ZIP bombs, path traversal metadata, and corrupted archives.
     */
    public function inspect(string $zipPath): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new HttpException(
                500,
                'PHP ZipArchive extension is required for archive inspection',
                'ZIP_EXTENSION_MISSING'
            );
        }

        $zip = new ZipArchive();
        $openResult = $zip->open($zipPath, ZipArchive::CHECKCONS);
        if ($openResult !== true) {
            throw new HttpException(
                422,
                sprintf('Invalid or corrupted ZIP archive (error code: %d)', (int) $openResult),
                'INVALID_ZIP_ARCHIVE',
                ['zip_error_code' => (int) $openResult]
            );
        }

        try {
            $numFiles = $zip->numFiles;
            if ($numFiles > $this->config->zipMaxEntries) {
                throw new HttpException(
                    422,
                    sprintf('ZIP contains too many entries (%d > %d limit)', $numFiles, $this->config->zipMaxEntries),
                    'ZIP_BOMB_DETECTED'
                );
            }

            $totalCompressed = 0;
            $totalUncompressed = 0;
            $suspiciousPaths = 0;
            $topLevelSet = [];
            $previewEntries = [];

            for ($i = 0; $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false) {
                    throw new HttpException(422, 'Failed to read ZIP central directory entry', 'INVALID_ZIP_ARCHIVE');
                }

                $rawName = (string) ($stat['name'] ?? '');
                $compSize = max(0, (int) ($stat['comp_size'] ?? 0));
                $uncompSize = max(0, (int) ($stat['size'] ?? 0));

                $totalCompressed += $compSize;
                $totalUncompressed += $uncompSize;

                // Protect against declared uncompressed size overflow / zip bomb
                if ($totalUncompressed > $this->config->zipMaxUncompressedBytes) {
                    throw new HttpException(
                        422,
                        'ZIP uncompressed size exceeds safety limit (possible ZIP bomb)',
                        'ZIP_BOMB_DETECTED',
                        ['max_uncompressed_bytes' => $this->config->zipMaxUncompressedBytes]
                    );
                }

                // Check per-entry compression ratio when meaningful (> 1 MiB uncompressed)
                if ($uncompSize > 1048576) {
                    $entryRatio = $compSize > 0 ? ($uncompSize / $compSize) : INF;
                    if ($entryRatio > $this->config->zipMaxCompressionRatio) {
                        throw new HttpException(
                            422,
                            sprintf(
                                'ZIP entry exceeds safe compression ratio (%.1fx > %.1fx limit)',
                                $entryRatio,
                                $this->config->zipMaxCompressionRatio
                            ),
                            'ZIP_BOMB_DETECTED'
                        );
                    }
                }

                $isSuspicious = $this->isSuspiciousEntryName($rawName);
                if ($isSuspicious) {
                    $suspiciousPaths++;
                }

                $safeName = $this->sanitizeEntryName($rawName);
                $isDir = str_ends_with(str_replace('\\', '/', $rawName), '/');

                // Extract top-level item name
                $parts = explode('/', ltrim($safeName, '/'));
                $topLevel = $parts[0] ?? $safeName;
                if ($topLevel !== '') {
                    $isTopDir = count($parts) > 1 || $isDir;
                    if (!isset($topLevelSet[$topLevel])) {
                        $topLevelSet[$topLevel] = [
                            'name' => $topLevel,
                            'is_directory' => $isTopDir,
                        ];
                    }
                }

                if (count($previewEntries) < $this->config->zipMaxPreviewEntries) {
                    $previewEntries[] = [
                        'name' => $safeName,
                        'size' => $uncompSize,
                        'compressed_size' => $compSize,
                        'is_directory' => $isDir,
                        'suspicious_path' => $isSuspicious,
                    ];
                }
            }

            $overallRatio = $totalCompressed > 0
                ? round($totalUncompressed / $totalCompressed, 2)
                : ($totalUncompressed > 0 ? 9999.0 : 1.0);

            if ($totalUncompressed > 10485760 && $overallRatio > $this->config->zipMaxCompressionRatio) {
                throw new HttpException(
                    422,
                    sprintf(
                        'ZIP overall compression ratio exceeds safety limit (%.1fx > %.1fx)',
                        $overallRatio,
                        $this->config->zipMaxCompressionRatio
                    ),
                    'ZIP_BOMB_DETECTED'
                );
            }

            $topLevelItems = array_values($topLevelSet);
            usort($topLevelItems, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

            return [
                'entry_count' => $numFiles,
                'top_level_count' => count($topLevelItems),
                'top_level_entries' => array_slice($topLevelItems, 0, $this->config->zipMaxPreviewEntries),
                'preview_entries' => $previewEntries,
                'total_uncompressed_bytes' => $totalUncompressed,
                'total_compressed_bytes' => $totalCompressed,
                'compression_ratio' => $overallRatio,
                'suspicious_path_count' => $suspiciousPaths,
                'truncated' => $numFiles > $this->config->zipMaxPreviewEntries,
            ];
        } finally {
            $zip->close();
        }
    }

    private function isSuspiciousEntryName(string $name): bool
    {
        if (str_contains($name, "\0")) {
            return true;
        }
        $normalized = str_replace('\\', '/', $name);
        if (str_starts_with($normalized, '/') || preg_match('/^[a-zA-Z]:\//', $normalized)) {
            return true;
        }
        $segments = explode('/', $normalized);
        foreach ($segments as $segment) {
            if ($segment === '..') {
                return true;
            }
        }
        return false;
    }

    private function sanitizeEntryName(string $name): string
    {
        $clean = str_replace("\0", '', $name);
        $clean = str_replace('\\', '/', $clean);
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', $clean) ?? '';
        $clean = preg_replace('/^[a-zA-Z]:\/+/', '', $clean) ?? $clean;
        $clean = ltrim($clean, '/');

        $segments = array_filter(
            explode('/', $clean),
            static fn (string $s): bool => $s !== '' && $s !== '.' && $s !== '..'
        );

        return $segments === [] ? '[redacted-unsafe-entry]' : implode('/', $segments);
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class ChunkRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function findByUploadAndIndex(string $uploadId, int $chunkIndex): ?array
    {
        $sql = <<<'SQL'
            SELECT upload_id, chunk_index, chunk_size, status, checksum, received_at
            FROM chunks
            WHERE upload_id = :upload_id AND chunk_index = :chunk_index
            LIMIT 1
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':upload_id' => $uploadId,
            ':chunk_index' => $chunkIndex,
        ]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        $row['chunk_index'] = (int) $row['chunk_index'];
        $row['chunk_size'] = (int) $row['chunk_size'];
        return $row;
    }

    public function listReceivedIndexes(string $uploadId): array
    {
        $sql = <<<'SQL'
            SELECT chunk_index
            FROM chunks
            WHERE upload_id = :upload_id AND status = 'UPLOADED'
            ORDER BY chunk_index ASC
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':upload_id' => $uploadId]);
        return array_map('intval', array_column($stmt->fetchAll(), 'chunk_index'));
    }

    public function listReceivedChunks(string $uploadId): array
    {
        $sql = <<<'SQL'
            SELECT chunk_index, chunk_size, status, checksum, received_at
            FROM chunks
            WHERE upload_id = :upload_id AND status = 'UPLOADED'
            ORDER BY chunk_index ASC
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':upload_id' => $uploadId]);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['chunk_index'] = (int) $row['chunk_index'];
            $row['chunk_size'] = (int) $row['chunk_size'];
        }
        return $rows;
    }

    public function countReceived(string $uploadId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM chunks WHERE upload_id = :upload_id AND status = 'UPLOADED'"
        );
        $stmt->execute([':upload_id' => $uploadId]);
        return (int) $stmt->fetchColumn();
    }

    public function sumReceivedBytes(string $uploadId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(SUM(chunk_size), 0) FROM chunks WHERE upload_id = :upload_id AND status = 'UPLOADED'"
        );
        $stmt->execute([':upload_id' => $uploadId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Inserts a chunk record idempotently using the UNIQUE(upload_id, chunk_index) constraint.
     * Returns true if newly inserted, false if it already existed.
     */
    public function recordUploaded(string $uploadId, int $chunkIndex, int $chunkSize, string $checksum): bool
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $now = gmdate('Y-m-d H:i:s.v');

        if ($driver === 'mysql') {
            $sql = <<<'SQL'
                INSERT IGNORE INTO chunks (upload_id, chunk_index, chunk_size, status, checksum, received_at)
                VALUES (:upload_id, :chunk_index, :chunk_size, 'UPLOADED', :checksum, :received_at)
            SQL;
        } else {
            $sql = <<<'SQL'
                INSERT OR IGNORE INTO chunks (upload_id, chunk_index, chunk_size, status, checksum, received_at)
                VALUES (:upload_id, :chunk_index, :chunk_size, 'UPLOADED', :checksum, :received_at)
            SQL;
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':upload_id' => $uploadId,
            ':chunk_index' => $chunkIndex,
            ':chunk_size' => $chunkSize,
            ':checksum' => strtolower($checksum),
            ':received_at' => $now,
        ]);

        return $stmt->rowCount() === 1;
    }
}

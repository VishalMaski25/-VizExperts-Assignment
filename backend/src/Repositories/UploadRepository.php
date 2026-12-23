<?php

declare(strict_types=1);

namespace App\Repositories;

use PDO;

final class UploadRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function create(array $data): array
    {
        $sql = <<<'SQL'
            INSERT INTO uploads (
                id, filename, total_size, chunk_size, total_chunks,
                status, fingerprint, fingerprint_mode, mime_type
            ) VALUES (
                :id, :filename, :total_size, :chunk_size, :total_chunks,
                'UPLOADING', :fingerprint, :fingerprint_mode, :mime_type
            )
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id' => $data['id'],
            ':filename' => $data['filename'],
            ':total_size' => $data['total_size'],
            ':chunk_size' => $data['chunk_size'],
            ':total_chunks' => $data['total_chunks'],
            ':fingerprint' => $data['fingerprint'],
            ':fingerprint_mode' => $data['fingerprint_mode'] ?? 'sampled-v1',
            ':mime_type' => $data['mime_type'] ?? 'application/zip',
        ]);

        return $this->findById($data['id']) ?? [];
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM uploads WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->normalizeRow($row);
    }

    public function findByIdForUpdate(string $id): ?array
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $lockClause = $driver === 'mysql' ? ' FOR UPDATE' : '';
        $stmt = $this->pdo->prepare('SELECT * FROM uploads WHERE id = :id LIMIT 1' . $lockClause);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->normalizeRow($row);
    }

    public function findResumableByFingerprint(string $fingerprint, int $totalSize): ?array
    {
        $sql = <<<'SQL'
            SELECT * FROM uploads
            WHERE fingerprint = :fingerprint
              AND total_size = :total_size
              AND status IN ('UPLOADING', 'PROCESSING', 'COMPLETED')
            ORDER BY
              CASE status
                WHEN 'UPLOADING' THEN 1
                WHEN 'PROCESSING' THEN 2
                WHEN 'COMPLETED' THEN 3
                ELSE 4
              END,
              updated_at DESC
            LIMIT 1
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':fingerprint' => $fingerprint,
            ':total_size' => $totalSize,
        ]);
        $row = $stmt->fetch();
        return $row === false ? null : $this->normalizeRow($row);
    }

    public function claimProcessing(string $id, int $staleSeconds): bool
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $sql = <<<'SQL'
                UPDATE uploads
                SET status = 'PROCESSING',
                    error_message = NULL,
                    updated_at = CURRENT_TIMESTAMP(3)
                WHERE id = :id
                  AND (
                    status = 'UPLOADING'
                    OR (status = 'FAILED')
                    OR (status = 'PROCESSING' AND updated_at < (UTC_TIMESTAMP(3) - INTERVAL :stale SECOND))
                  )
            SQL;
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':id', $id);
            $stmt->bindValue(':stale', $staleSeconds, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->rowCount() === 1;
        }

        // Portable fallback (e.g., SQLite in local unit tests)
        $cutoff = gmdate('Y-m-d H:i:s', time() - $staleSeconds);
        $now = gmdate('Y-m-d H:i:s');
        $sql = <<<'SQL'
            UPDATE uploads
            SET status = 'PROCESSING',
                error_message = NULL,
                updated_at = :now
            WHERE id = :id
              AND (
                status = 'UPLOADING'
                OR status = 'FAILED'
                OR (status = 'PROCESSING' AND updated_at < :cutoff)
              )
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id' => $id,
            ':now' => $now,
            ':cutoff' => $cutoff,
        ]);
        return $stmt->rowCount() === 1;
    }

    public function markCompleted(string $id, string $finalHash, array $zipSummary): void
    {
        $sql = <<<'SQL'
            UPDATE uploads
            SET status = 'COMPLETED',
                final_hash = :final_hash,
                zip_summary = :zip_summary,
                error_message = NULL,
                completed_at = :completed_at,
                updated_at = :updated_at
            WHERE id = :id
        SQL;
        $now = gmdate('Y-m-d H:i:s.v');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id' => $id,
            ':final_hash' => $finalHash,
            ':zip_summary' => json_encode($zipSummary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ':completed_at' => $now,
            ':updated_at' => $now,
        ]);
    }

    public function markFailed(string $id, string $message): void
    {
        $sql = <<<'SQL'
            UPDATE uploads
            SET status = 'FAILED',
                error_message = :message,
                updated_at = :updated_at
            WHERE id = :id
              AND status = 'PROCESSING'
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':id' => $id,
            ':message' => mb_substr($message, 0, 1020),
            ':updated_at' => gmdate('Y-m-d H:i:s.v'),
        ]);
    }

    public function touch(string $id): void
    {
        $stmt = $this->pdo->prepare('UPDATE uploads SET updated_at = :updated_at WHERE id = :id');
        $stmt->execute([
            ':id' => $id,
            ':updated_at' => gmdate('Y-m-d H:i:s.v'),
        ]);
    }

    public function deleteById(string $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM uploads WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public function findExpiredIncomplete(int $retentionHours): array
    {
        $cutoff = gmdate('Y-m-d H:i:s.v', time() - ($retentionHours * 3600));
        $sql = <<<'SQL'
            SELECT * FROM uploads
            WHERE status IN ('UPLOADING', 'FAILED', 'CANCELLED')
              AND updated_at < :cutoff
            ORDER BY updated_at ASC
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':cutoff' => $cutoff]);
        return array_map([$this, 'normalizeRow'], $stmt->fetchAll());
    }

    public function findAllActiveIds(): array
    {
        $stmt = $this->pdo->query("SELECT id FROM uploads WHERE status IN ('UPLOADING', 'PROCESSING', 'FAILED')");
        return array_column($stmt->fetchAll(), 'id');
    }

    public function getDriverName(): string
    {
        return (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    private function normalizeRow(array $row): array
    {
        $row['total_size'] = (int) $row['total_size'];
        $row['chunk_size'] = (int) $row['chunk_size'];
        $row['total_chunks'] = (int) $row['total_chunks'];
        if (isset($row['zip_summary']) && is_string($row['zip_summary'])) {
            $decoded = json_decode($row['zip_summary'], true);
            $row['zip_summary'] = is_array($decoded) ? $decoded : null;
        }
        return $row;
    }
}

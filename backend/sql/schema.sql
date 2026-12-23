-- Large ZIP File Chunk Upload and Resume System
-- MySQL 8.0 Schema

CREATE DATABASE IF NOT EXISTS zip_uploader
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE zip_uploader;

CREATE TABLE IF NOT EXISTS uploads (
    id              CHAR(36)        NOT NULL COMMENT 'UUID v4 upload identifier',
    filename        VARCHAR(255)    NOT NULL COMMENT 'Sanitized original filename',
    total_size      BIGINT UNSIGNED NOT NULL COMMENT 'Expected total file size in bytes',
    chunk_size      INT UNSIGNED    NOT NULL DEFAULT 5242880 COMMENT 'Chunk size in bytes (5MB)',
    total_chunks    INT UNSIGNED    NOT NULL COMMENT 'Total number of chunks expected',
    status          ENUM('UPLOADING', 'PROCESSING', 'COMPLETED', 'FAILED', 'CANCELLED')
                                    NOT NULL DEFAULT 'UPLOADING',
    fingerprint     CHAR(64)        NOT NULL COMMENT 'Client-side file identity fingerprint (SHA-256 hex)',
    fingerprint_mode VARCHAR(32)    NOT NULL DEFAULT 'sampled-v1' COMMENT 'full-sha256 or sampled-v1',
    final_hash      CHAR(64)        NULL COMMENT 'Server-computed full-file SHA-256 integrity hash',
    mime_type       VARCHAR(128)    NULL,
    zip_summary     JSON            NULL COMMENT 'Central directory inspection metadata',
    error_message   VARCHAR(1024)   NULL,
    created_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at      DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    completed_at    DATETIME(3)     NULL,
    PRIMARY KEY (id),
    INDEX idx_uploads_fingerprint_status (fingerprint, status),
    INDEX idx_uploads_status_updated (status, updated_at),
    INDEX idx_uploads_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS chunks (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    upload_id       CHAR(36)        NOT NULL,
    chunk_index     INT UNSIGNED    NOT NULL,
    chunk_size      INT UNSIGNED    NOT NULL COMMENT 'Actual byte size of this chunk',
    status          ENUM('UPLOADED') NOT NULL DEFAULT 'UPLOADED',
    checksum        CHAR(64)        NOT NULL COMMENT 'SHA-256 hex digest of this chunk',
    received_at     DATETIME(3)     NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    PRIMARY KEY (id),
    UNIQUE KEY uq_chunks_upload_index (upload_id, chunk_index),
    INDEX idx_chunks_upload_status (upload_id, status),
    CONSTRAINT fk_chunks_upload
        FOREIGN KEY (upload_id) REFERENCES uploads(id)
        ON DELETE CASCADE
        ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

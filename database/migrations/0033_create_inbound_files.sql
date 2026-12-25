-- Letöltött fájlok. Az SHA-256 minden csatornára egyedi: azonos tartalom nem dolgozható fel kétszer.
-- Az original_name csak adat, útvonalban a generált stored_name szerepel.
CREATE TABLE inbound_files (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    channel_id       BIGINT UNSIGNED NOT NULL,
    original_name    VARCHAR(255) NOT NULL,
    stored_name      VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    size_bytes       BIGINT UNSIGNED NOT NULL,
    sha256           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status           VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'RECEIVED',
    attempt_count    INT UNSIGNED NOT NULL DEFAULT 0,
    received_at      DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    finished_at      DATETIME(3) NULL COMMENT 'Az utolsó feldolgozás vagy elvetés vége',
    rejected_by      BIGINT UNSIGNED NULL,
    rejection_reason VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_files_sha256 (sha256),
    UNIQUE KEY uq_inbound_files_stored_name (stored_name),
    KEY ix_inbound_files_status (status, received_at),
    KEY ix_inbound_files_channel (channel_id, received_at),
    KEY ix_inbound_files_rejected_by (rejected_by),
    CONSTRAINT fk_inbound_files_channel FOREIGN KEY (channel_id)
        REFERENCES interface_channels (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_files_rejected_by FOREIGN KEY (rejected_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_files_sha256 CHECK (REGEXP_LIKE(sha256, '^[0-9a-f]{64}$')),
    CONSTRAINT ck_inbound_files_stored_name CHECK (REGEXP_LIKE(stored_name, '^[A-Za-z0-9_-]+([.][A-Za-z0-9]+)?$')),
    CONSTRAINT ck_inbound_files_status CHECK (
        status IN ('RECEIVED', 'PROCESSING', 'PROCESSED', 'FAILED', 'REJECTED')
    ),
    CONSTRAINT ck_inbound_files_attempts CHECK (status = 'RECEIVED' OR attempt_count > 0),
    CONSTRAINT ck_inbound_files_finished CHECK (
        (status IN ('PROCESSED', 'FAILED', 'REJECTED')) = (finished_at IS NOT NULL)
    ),
    CONSTRAINT ck_inbound_files_rejected CHECK (
        (status = 'REJECTED' AND rejected_by IS NOT NULL AND rejection_reason IS NOT NULL
            AND TRIM(rejection_reason) <> '')
        OR (status <> 'REJECTED' AND rejected_by IS NULL AND rejection_reason IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

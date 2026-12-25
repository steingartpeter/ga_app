-- Kimenő fájlok. Az üzleti tranzakció csak a sort írja, a küldést a bin/send-outbox végzi.
-- A channel_id NULL, ha a tulajdonosnak még nincs kimenő csatornája: a sor ekkor vár.
CREATE TABLE outbox_messages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id        BIGINT UNSIGNED NOT NULL,
    channel_id      BIGINT UNSIGNED NULL,
    message_type    VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reference_id    BIGINT UNSIGNED NOT NULL,
    file_name       VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    content         MEDIUMTEXT NOT NULL,
    status          VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'PENDING',
    attempt_count   INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    last_error      VARCHAR(500) NULL,
    created_at      DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    sent_at         DATETIME(3) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_outbox_messages_reference (message_type, reference_id),
    KEY ix_outbox_messages_due (status, next_attempt_at),
    KEY ix_outbox_messages_owner (owner_id, created_at),
    KEY ix_outbox_messages_channel (channel_id, owner_id),
    CONSTRAINT fk_outbox_messages_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT,
    CONSTRAINT fk_outbox_messages_channel FOREIGN KEY (channel_id, owner_id)
        REFERENCES interface_channel_owners (channel_id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT ck_outbox_messages_type CHECK (message_type IN ('RECEIPT_FEEDBACK')),
    CONSTRAINT ck_outbox_messages_file_name CHECK (REGEXP_LIKE(file_name, '^[A-Za-z0-9_-]+[.][A-Za-z0-9]+$')),
    CONSTRAINT ck_outbox_messages_status CHECK (status IN ('PENDING', 'SENDING', 'SENT', 'FAILED')),
    CONSTRAINT ck_outbox_messages_sent CHECK ((status = 'SENT') = (sent_at IS NOT NULL)),
    CONSTRAINT ck_outbox_messages_channel CHECK (status = 'PENDING' OR channel_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

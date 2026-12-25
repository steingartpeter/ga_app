-- Feldolgozási hibák próbálkozásonként, csak bővíthető. Az owner_id NULL, ha a sor tulajdonosa nem
-- állapítható meg: ezt a hibát a csak saját tulajdonost látó felhasználó nem kaphatja meg.
CREATE TABLE inbound_file_errors (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inbound_file_id BIGINT UNSIGNED NOT NULL,
    attempt         INT UNSIGNED NOT NULL,
    owner_id        BIGINT UNSIGNED NULL,
    line_number     INT UNSIGNED NULL,
    field           VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    received_value  VARCHAR(255) NULL,
    code            VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message         VARCHAR(500) NOT NULL,
    created_at      DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    KEY ix_inbound_file_errors_file (inbound_file_id, attempt, line_number),
    KEY ix_inbound_file_errors_owner (owner_id, inbound_file_id),
    CONSTRAINT fk_inbound_file_errors_file FOREIGN KEY (inbound_file_id)
        REFERENCES inbound_files (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_file_errors_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_file_errors_attempt CHECK (attempt > 0),
    CONSTRAINT ck_inbound_file_errors_line CHECK (line_number IS NULL OR line_number > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

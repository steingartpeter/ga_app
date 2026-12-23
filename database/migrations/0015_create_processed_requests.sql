-- Idempotencia. A sor a művelet tranzakciójának első utasításával jön létre, a response a
-- véglegesítés előtt kerül bele. Visszagörgetéskor a sor is eltűnik, a kérés ismételhető.
-- A request_hash felismeri, ha ugyanaz az azonosító más tartalommal érkezik.
CREATE TABLE processed_requests (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id   CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
    user_id      BIGINT UNSIGNED NOT NULL,
    action       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    response     JSON NULL,
    created_at   DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_processed_requests_request_id (request_id),
    KEY ix_processed_requests_user (user_id),
    CONSTRAINT fk_processed_requests_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_processed_requests_request_id CHECK (CHAR_LENGTH(request_id) = 36)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

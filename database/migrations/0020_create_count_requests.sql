-- Leltárkérés. A feldolgozás állapotát a leltármodul migrációja adja hozzá.
CREATE TABLE count_requests (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id         BIGINT UNSIGNED NOT NULL,
    location_id      BIGINT UNSIGNED NOT NULL,
    item_id          BIGINT UNSIGNED NOT NULL,
    reason_code      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transfer_task_id BIGINT UNSIGNED NULL,
    requested_by     BIGINT UNSIGNED NOT NULL,
    requested_at     DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    KEY ix_count_requests_item (owner_id, item_id),
    KEY ix_count_requests_location (location_id, requested_at),
    KEY ix_count_requests_task (transfer_task_id),
    KEY ix_count_requests_requested_by (requested_by),
    CONSTRAINT fk_count_requests_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_count_requests_location FOREIGN KEY (location_id) REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_count_requests_task FOREIGN KEY (transfer_task_id)
        REFERENCES transfer_tasks (id) ON DELETE RESTRICT,
    CONSTRAINT fk_count_requests_requested_by FOREIGN KEY (requested_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_count_requests_reason CHECK (
        reason_code IN ('TRANSFER_DIFFERENCE', 'PICK_SHORTAGE', 'LOCATION_NOT_EMPTY')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

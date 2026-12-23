-- Készletművelet: a stock_movements soraiban közös adatok és a közös műveletazonosító.
-- Csak bővíthető. A két összetett egyedi kulcs idegen kulcsok célja: a mozgássor, a
-- visszakönyvelés és a feladat csak azonos tulajdonosra, cikkre és mennyiségre hivatkozhat.
CREATE TABLE stock_operations (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    processed_request_id  BIGINT UNSIGNED NOT NULL,
    movement_type         VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    owner_id              BIGINT UNSIGNED NOT NULL,
    item_id               BIGINT UNSIGNED NOT NULL,
    quantity              INT NOT NULL,
    reverses_operation_id BIGINT UNSIGNED NULL,
    reason_code           VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reason_text           VARCHAR(500) NULL,
    reference_type        VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reference_id          BIGINT UNSIGNED NULL,
    user_id               BIGINT UNSIGNED NOT NULL,
    created_at            DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_operations_line (id, owner_id, item_id, movement_type, quantity),
    UNIQUE KEY uq_stock_operations_quantity (id, owner_id, item_id, quantity),
    UNIQUE KEY uq_stock_operations_reverses (reverses_operation_id),
    KEY ix_stock_operations_reverses (reverses_operation_id, owner_id, item_id, quantity),
    KEY ix_stock_operations_request (processed_request_id),
    KEY ix_stock_operations_owner_time (owner_id, created_at),
    KEY ix_stock_operations_item_time (owner_id, item_id, created_at),
    KEY ix_stock_operations_reference (reference_type, reference_id),
    KEY ix_stock_operations_user (user_id),
    CONSTRAINT fk_stock_operations_request FOREIGN KEY (processed_request_id)
        REFERENCES processed_requests (id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_operations_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_operations_reverses FOREIGN KEY (reverses_operation_id, owner_id, item_id, quantity)
        REFERENCES stock_operations (id, owner_id, item_id, quantity) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_operations_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_stock_operations_type CHECK (movement_type IN (
        'RECEIPT', 'PUTAWAY', 'TRANSFER', 'BLOCK', 'UNBLOCK', 'SCRAP', 'REVERSAL', 'PICK', 'SHIP', 'COUNT_ADJUST'
    )),
    CONSTRAINT ck_stock_operations_quantity CHECK (quantity > 0),
    CONSTRAINT ck_stock_operations_reversal CHECK ((movement_type = 'REVERSAL') = (reverses_operation_id IS NOT NULL)),
    CONSTRAINT ck_stock_operations_scrap_reason CHECK (
        movement_type <> 'SCRAP' OR (reason_text IS NOT NULL AND TRIM(reason_text) <> '')
    ),
    CONSTRAINT ck_stock_operations_reference CHECK ((reference_type IS NULL) = (reference_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

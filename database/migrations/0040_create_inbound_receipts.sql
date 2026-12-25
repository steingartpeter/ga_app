-- Átvétel: egy RECEIPT készletművelet, egy kolli egy cikkére. A hely, a készletállapot, az átvevő és az
-- idő a készletműveletből olvasható. Az idegen kulcs miatt a mennyiség egyezik a műveletével.
CREATE TABLE inbound_receipts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    package_id               BIGINT UNSIGNED NOT NULL,
    owner_id                 BIGINT UNSIGNED NOT NULL,
    item_id                  BIGINT UNSIGNED NOT NULL,
    stock_operation_id       BIGINT UNSIGNED NOT NULL,
    quantity                 INT NOT NULL,
    status                   VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'VALID',
    reversal_operation_id    BIGINT UNSIGNED NULL,
    replacement_receipt_id   BIGINT UNSIGNED NULL,
    reported_quantity        INT NULL COMMENT 'Leltárra váró átvétel valós mennyisége',
    corrected_by             BIGINT UNSIGNED NULL,
    corrected_at             DATETIME(3) NULL,
    correction_reason        VARCHAR(500) NULL,
    receipt_movement_type    VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS ('RECEIPT') STORED NOT NULL,
    reversal_movement_type   VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS ('REVERSAL') STORED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_receipts_operation (stock_operation_id),
    UNIQUE KEY uq_inbound_receipts_reversal (reversal_operation_id),
    UNIQUE KEY uq_inbound_receipts_replacement (replacement_receipt_id),
    UNIQUE KEY uq_inbound_receipts_item (id, owner_id, item_id),
    UNIQUE KEY uq_inbound_receipts_package_item (id, package_id, owner_id, item_id),
    KEY ix_inbound_receipts_package (package_id, owner_id),
    KEY ix_inbound_receipts_item (owner_id, item_id),
    KEY ix_inbound_receipts_operation (stock_operation_id, owner_id, item_id, receipt_movement_type, quantity),
    KEY ix_inbound_receipts_reversal (reversal_operation_id, owner_id, item_id, reversal_movement_type, quantity),
    KEY ix_inbound_receipts_replacement (replacement_receipt_id, package_id, owner_id, item_id),
    KEY ix_inbound_receipts_corrected_by (corrected_by),
    CONSTRAINT fk_inbound_receipts_package FOREIGN KEY (package_id, owner_id)
        REFERENCES inbound_packages (id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_receipts_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_receipts_operation
        FOREIGN KEY (stock_operation_id, owner_id, item_id, receipt_movement_type, quantity)
        REFERENCES stock_operations (id, owner_id, item_id, movement_type, quantity) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_receipts_reversal
        FOREIGN KEY (reversal_operation_id, owner_id, item_id, reversal_movement_type, quantity)
        REFERENCES stock_operations (id, owner_id, item_id, movement_type, quantity) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_receipts_replacement FOREIGN KEY (replacement_receipt_id, package_id, owner_id, item_id)
        REFERENCES inbound_receipts (id, package_id, owner_id, item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_receipts_corrected_by FOREIGN KEY (corrected_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_receipts_quantity CHECK (quantity > 0),
    CONSTRAINT ck_inbound_receipts_status CHECK (status IN ('VALID', 'REVERSED', 'COUNT_REQUESTED')),
    CONSTRAINT ck_inbound_receipts_reversed CHECK (
        (status = 'REVERSED') = (reversal_operation_id IS NOT NULL)
        AND (status = 'REVERSED' OR replacement_receipt_id IS NULL)
    ),
    CONSTRAINT ck_inbound_receipts_reported CHECK (
        (status = 'COUNT_REQUESTED') = (reported_quantity IS NOT NULL)
        AND (reported_quantity IS NULL OR (reported_quantity >= 0 AND reported_quantity < quantity))
    ),
    CONSTRAINT ck_inbound_receipts_corrected CHECK (
        (status = 'VALID' AND corrected_by IS NULL AND corrected_at IS NULL AND correction_reason IS NULL)
        OR (status <> 'VALID' AND corrected_by IS NOT NULL AND corrected_at IS NOT NULL
            AND correction_reason IS NOT NULL AND TRIM(correction_reason) <> '')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

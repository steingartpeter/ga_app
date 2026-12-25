-- Az átvett darabok elosztása a kolli azonos cikkű tételei között, csak bővíthető.
CREATE TABLE inbound_receipt_lines (
    receipt_id BIGINT UNSIGNED NOT NULL,
    line_id    BIGINT UNSIGNED NOT NULL,
    package_id BIGINT UNSIGNED NOT NULL,
    owner_id   BIGINT UNSIGNED NOT NULL,
    item_id    BIGINT UNSIGNED NOT NULL,
    quantity   INT NOT NULL,
    PRIMARY KEY (receipt_id, line_id),
    KEY ix_inbound_receipt_lines_receipt (receipt_id, package_id, owner_id, item_id),
    KEY ix_inbound_receipt_lines_line (line_id, package_id, owner_id, item_id),
    CONSTRAINT fk_inbound_receipt_lines_receipt FOREIGN KEY (receipt_id, package_id, owner_id, item_id)
        REFERENCES inbound_receipts (id, package_id, owner_id, item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_receipt_lines_line FOREIGN KEY (line_id, package_id, owner_id, item_id)
        REFERENCES inbound_lines (id, package_id, owner_id, item_id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_receipt_lines_quantity CHECK (quantity > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

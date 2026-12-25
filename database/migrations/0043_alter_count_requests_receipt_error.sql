-- Leltárkérés téves átvétel miatt, ha a különbség már nincs az átvételi helyen (spec-02, 3.7).
ALTER TABLE count_requests
    ADD COLUMN inbound_receipt_id BIGINT UNSIGNED NULL AFTER transfer_task_id,
    ADD UNIQUE KEY uq_count_requests_receipt (inbound_receipt_id),
    ADD KEY ix_count_requests_receipt (inbound_receipt_id, owner_id, item_id),
    ADD CONSTRAINT fk_count_requests_receipt FOREIGN KEY (inbound_receipt_id, owner_id, item_id)
        REFERENCES inbound_receipts (id, owner_id, item_id) ON DELETE RESTRICT,
    DROP CHECK ck_count_requests_reason,
    ADD CONSTRAINT ck_count_requests_reason CHECK (
        reason_code IN ('TRANSFER_DIFFERENCE', 'PICK_SHORTAGE', 'LOCATION_NOT_EMPTY', 'RECEIPT_ERROR')
    ),
    ADD CONSTRAINT ck_count_requests_receipt CHECK (
        (reason_code = 'RECEIPT_ERROR') = (inbound_receipt_id IS NOT NULL)
    );

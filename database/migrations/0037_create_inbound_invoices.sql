-- Beszállítói (proforma) számla. Tulajdonosonként egyszer kerülhet be, visszavont avizó számlája is foglalt marad.
CREATE TABLE inbound_invoices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    notice_id      BIGINT UNSIGNED NOT NULL,
    owner_id       BIGINT UNSIGNED NOT NULL,
    invoice_number VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_invoices_number (owner_id, invoice_number),
    UNIQUE KEY uq_inbound_invoices_notice (id, notice_id, owner_id),
    KEY ix_inbound_invoices_notice (notice_id, owner_id),
    CONSTRAINT fk_inbound_invoices_notice FOREIGN KEY (notice_id, owner_id)
        REFERENCES inbound_notices (id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_invoices_number CHECK (invoice_number <> '' AND invoice_number = TRIM(invoice_number))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

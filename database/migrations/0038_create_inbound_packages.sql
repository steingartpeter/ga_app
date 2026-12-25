-- Kolli. Egy kolli egy tulajdonosé. Az UNADVISED kolli nem szerepelt a listán, számlája ismeretlen lehet.
CREATE TABLE inbound_packages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    notice_id       BIGINT UNSIGNED NOT NULL,
    owner_id        BIGINT UNSIGNED NOT NULL,
    invoice_id      BIGINT UNSIGNED NULL,
    package_number  VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
    package_type    VARCHAR(64) NULL,
    sequence_number INT UNSIGNED NULL,
    origin          VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status          VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'EXPECTED',
    arrived_by      BIGINT UNSIGNED NULL,
    arrived_at      DATETIME(3) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_packages_number (notice_id, package_number),
    UNIQUE KEY uq_inbound_packages_notice (id, notice_id, owner_id),
    UNIQUE KEY uq_inbound_packages_owner (id, owner_id),
    KEY ix_inbound_packages_notice (notice_id, owner_id),
    KEY ix_inbound_packages_invoice (invoice_id, notice_id, owner_id),
    KEY ix_inbound_packages_scan (package_number, status),
    KEY ix_inbound_packages_arrived_by (arrived_by),
    CONSTRAINT fk_inbound_packages_notice FOREIGN KEY (notice_id, owner_id)
        REFERENCES inbound_notices (id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_packages_invoice FOREIGN KEY (invoice_id, notice_id, owner_id)
        REFERENCES inbound_invoices (id, notice_id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_packages_arrived_by FOREIGN KEY (arrived_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_packages_number CHECK (package_number <> '' AND package_number = TRIM(package_number)),
    CONSTRAINT ck_inbound_packages_origin CHECK (
        origin = 'UNADVISED' OR (origin = 'ADVISED' AND invoice_id IS NOT NULL AND sequence_number IS NOT NULL)
    ),
    CONSTRAINT ck_inbound_packages_status CHECK (status IN ('EXPECTED', 'ARRIVED')),
    CONSTRAINT ck_inbound_packages_arrived CHECK (
        (status = 'ARRIVED') = (arrived_at IS NOT NULL) AND (status = 'ARRIVED') = (arrived_by IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

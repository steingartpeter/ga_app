-- Avizó: egy szállítmány egy tulajdonosra eső része. A shipment_number az idegen kulcs miatt egyezik a
-- szállítmányéval, így tulajdonosonként egyszer kerülhet be.
CREATE TABLE inbound_notices (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    shipment_id     BIGINT UNSIGNED NOT NULL,
    shipment_number VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
    owner_id        BIGINT UNSIGNED NOT NULL,
    status          VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ANNOUNCED',
    created_at      DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    closed_by       BIGINT UNSIGNED NULL,
    closed_at       DATETIME(3) NULL,
    closing_note    VARCHAR(500) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_notices_shipment_owner (shipment_id, owner_id),
    UNIQUE KEY uq_inbound_notices_owner_number (owner_id, shipment_number),
    UNIQUE KEY uq_inbound_notices_owner (id, owner_id),
    KEY ix_inbound_notices_shipment (shipment_id, shipment_number),
    KEY ix_inbound_notices_status (status, created_at),
    KEY ix_inbound_notices_closed_by (closed_by),
    CONSTRAINT fk_inbound_notices_shipment FOREIGN KEY (shipment_id, shipment_number)
        REFERENCES inbound_shipments (id, shipment_number) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_notices_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_notices_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_notices_status CHECK (
        status IN ('ANNOUNCED', 'RECEIVING', 'DISCREPANCY', 'CLOSED', 'CANCELLED')
    ),
    CONSTRAINT ck_inbound_notices_closed CHECK (
        (status IN ('CLOSED', 'CANCELLED')) = (closed_at IS NOT NULL)
        AND (status IN ('CLOSED', 'CANCELLED')) = (closed_by IS NOT NULL)
    ),
    CONSTRAINT ck_inbound_notices_cancel_note CHECK (
        status <> 'CANCELLED' OR (closing_note IS NOT NULL AND TRIM(closing_note) <> '')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

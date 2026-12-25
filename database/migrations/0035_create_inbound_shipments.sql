-- Szállítmány (kamion). Több tulajdonosé is lehet, ezért nincs owner_id-je; állapota az avizóiból következik.
CREATE TABLE inbound_shipments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    source          VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    inbound_file_id BIGINT UNSIGNED NULL,
    shipment_number VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
    carrier_name    VARCHAR(190) NULL,
    vehicle_plate   VARCHAR(32) NULL,
    departed_on     DATE NULL,
    created_by      BIGINT UNSIGNED NULL,
    created_at      DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_shipments_file_number (inbound_file_id, shipment_number),
    UNIQUE KEY uq_inbound_shipments_number (id, shipment_number),
    KEY ix_inbound_shipments_number (shipment_number),
    KEY ix_inbound_shipments_created_by (created_by),
    CONSTRAINT fk_inbound_shipments_file FOREIGN KEY (inbound_file_id)
        REFERENCES inbound_files (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_shipments_created_by FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_shipments_number CHECK (shipment_number <> '' AND shipment_number = TRIM(shipment_number)),
    CONSTRAINT ck_inbound_shipments_source CHECK (
        (source = 'FILE' AND inbound_file_id IS NOT NULL AND created_by IS NULL
            AND carrier_name IS NOT NULL AND vehicle_plate IS NOT NULL AND departed_on IS NOT NULL)
        OR (source = 'MANUAL' AND inbound_file_id IS NULL AND created_by IS NOT NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

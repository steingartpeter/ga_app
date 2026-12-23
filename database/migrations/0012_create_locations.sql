-- Tárhelyek. Az owner_id a hely aktuális tulajdonosa; összerendelés és készlet nélkül NULL.
-- Az uq_locations_owner_type és az uq_locations_type csak idegen kulcsok célja: ezek miatt
-- a tulajdonos és a típus nem változhat, amíg készlet, összerendelés vagy nyitott feladat köti.
CREATE TABLE locations (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    barcode    VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
    type       VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status     VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ACTIVE',
    owner_id   BIGINT UNSIGNED NULL,
    created_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_locations_barcode (barcode),
    UNIQUE KEY uq_locations_owner_type (id, owner_id, type),
    UNIQUE KEY uq_locations_type (id, type),
    KEY ix_locations_owner (owner_id),
    KEY ix_locations_type_status (type, status, owner_id),
    CONSTRAINT fk_locations_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT,
    CONSTRAINT ck_locations_barcode CHECK (barcode <> '' AND barcode = TRIM(barcode)),
    CONSTRAINT ck_locations_type CHECK (type IN ('RECEIVING', 'STORAGE', 'PACKING', 'SHIPPING', 'BLOCKED')),
    CONSTRAINT ck_locations_status CHECK (status IN ('ACTIVE', 'LOCKED', 'COUNTING', 'INACTIVE')),
    CONSTRAINT ck_locations_inactive_has_no_owner CHECK (status <> 'INACTIVE' OR owner_id IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

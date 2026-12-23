-- Cikkek. Az uq_items_owner_id az összetett (owner_id, item_id) idegen kulcsok célja.
CREATE TABLE items (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id    BIGINT UNSIGNED NOT NULL,
    item_number VARCHAR(64) COLLATE utf8mb4_0900_as_ci NOT NULL,
    name        VARCHAR(190) NOT NULL,
    barcode     VARCHAR(64) COLLATE utf8mb4_0900_bin NULL,
    status      VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ACTIVE',
    created_at  DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_items_owner_id (owner_id, id),
    UNIQUE KEY uq_items_owner_item_number (owner_id, item_number),
    UNIQUE KEY uq_items_owner_barcode (owner_id, barcode),
    CONSTRAINT fk_items_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT,
    CONSTRAINT ck_items_item_number CHECK (item_number <> '' AND item_number = TRIM(item_number)),
    CONSTRAINT ck_items_barcode CHECK (barcode <> '' AND barcode = TRIM(barcode)),
    CONSTRAINT ck_items_status CHECK (status IN ('ACTIVE', 'PHASING_OUT', 'DISCONTINUED'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

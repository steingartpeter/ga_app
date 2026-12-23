-- Aktuális készlet. Csak a StockMovementService írhatja.
-- FIGYELEM: az uq_stock_key maradjon az egyetlen egyedi kulcs az elsődleges mellett. Az
-- INSERT ... ON DUPLICATE KEY UPDATE bármelyik egyedi kulcs ütközésére frissít, ezért egy
-- második kulcs (pl. helyenként egy sor) más cikk sorához adná a mennyiséget.
-- HU bevezetésekor: a ck_stock_no_hu törlendő, és idegen kulcs kerül a handling_unit_id-re.
CREATE TABLE stock (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id          BIGINT UNSIGNED NOT NULL,
    item_id           BIGINT UNSIGNED NOT NULL,
    location_id       BIGINT UNSIGNED NOT NULL,
    location_type     VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    handling_unit_id  BIGINT UNSIGNED NULL,
    hu_key            BIGINT UNSIGNED AS (COALESCE(handling_unit_id, 0)) STORED NOT NULL,
    stock_status      VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'AVAILABLE',
    quantity          INT NOT NULL,
    reserved_quantity INT NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_key (owner_id, item_id, location_id, hu_key, stock_status),
    KEY ix_stock_location (location_id, owner_id, location_type),
    CONSTRAINT fk_stock_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_location FOREIGN KEY (location_id, owner_id, location_type)
        REFERENCES locations (id, owner_id, type) ON DELETE RESTRICT,
    CONSTRAINT ck_stock_quantity CHECK (quantity >= 0),
    CONSTRAINT ck_stock_reserved CHECK (reserved_quantity BETWEEN 0 AND quantity),
    CONSTRAINT ck_stock_status CHECK (stock_status IN ('AVAILABLE', 'DAMAGED', 'ON_HOLD')),
    CONSTRAINT ck_stock_status_by_type CHECK (
        (location_type <> 'STORAGE' OR stock_status = 'AVAILABLE')
        AND (location_type <> 'BLOCKED' OR stock_status <> 'AVAILABLE')
    ),
    CONSTRAINT ck_stock_no_hu CHECK (handling_unit_id IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

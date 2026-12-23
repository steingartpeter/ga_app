-- Mozgásnapló, csak bővíthető. Két helyet érintő művelet két sor: -n a forráson, +n a célon.
-- Az idegen kulcs miatt a sor abszolút mennyisége egyezik a műveletével, az uq_..._direction
-- miatt pedig irányonként egy sor lehet.
CREATE TABLE stock_movements (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    operation_id      BIGINT UNSIGNED NOT NULL,
    movement_type     VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    owner_id          BIGINT UNSIGNED NOT NULL,
    item_id           BIGINT UNSIGNED NOT NULL,
    location_id       BIGINT UNSIGNED NOT NULL,
    handling_unit_id  BIGINT UNSIGNED NULL,
    stock_status      VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    quantity          INT NOT NULL,
    absolute_quantity INT AS (ABS(quantity)) STORED NOT NULL,
    direction         TINYINT AS (SIGN(quantity)) STORED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_stock_movements_direction (operation_id, direction),
    KEY ix_stock_movements_operation (operation_id, owner_id, item_id, movement_type, absolute_quantity),
    KEY ix_stock_movements_stock_key (owner_id, item_id, location_id, stock_status),
    KEY ix_stock_movements_location (location_id),
    CONSTRAINT fk_stock_movements_operation
        FOREIGN KEY (operation_id, owner_id, item_id, movement_type, absolute_quantity)
        REFERENCES stock_operations (id, owner_id, item_id, movement_type, quantity) ON DELETE RESTRICT,
    CONSTRAINT fk_stock_movements_location FOREIGN KEY (location_id) REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT ck_stock_movements_status CHECK (stock_status IN ('AVAILABLE', 'DAMAGED', 'ON_HOLD')),
    CONSTRAINT ck_stock_movements_quantity CHECK (quantity <> 0),
    CONSTRAINT ck_stock_movements_sign CHECK (
        (movement_type <> 'RECEIPT' OR quantity > 0)
        AND (movement_type NOT IN ('SCRAP', 'SHIP') OR quantity < 0)
    ),
    CONSTRAINT ck_stock_movements_no_hu CHECK (handling_unit_id IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

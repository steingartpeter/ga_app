-- Avizótétel. Avizált tétel kulcsa a kolli és a beszerzési tétel, nem avizálté a kolli és a cikk:
-- az unadvised_item_id avizált tételnél NULL, ezért csak a nem avizáltakra ad egyediséget.
-- Az id a fájl sorrendjét követi; a készletre vett darabok ebben a sorrendben oszlanak szét.
CREATE TABLE inbound_lines (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    package_id             BIGINT UNSIGNED NOT NULL,
    owner_id               BIGINT UNSIGNED NOT NULL,
    item_id                BIGINT UNSIGNED NOT NULL,
    origin                 VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    purchase_order_number  VARCHAR(64) COLLATE utf8mb4_0900_bin NULL,
    purchase_order_line    VARCHAR(32) COLLATE utf8mb4_0900_bin NULL,
    expected_quantity      INT NOT NULL,
    received_quantity      INT NOT NULL DEFAULT 0,
    damaged_quantity       INT NOT NULL DEFAULT 0,
    on_hold_quantity       INT NOT NULL DEFAULT 0,
    count_pending_quantity INT NOT NULL DEFAULT 0 COMMENT 'Téves átvétel, amelyet a leltár javít',
    value_amount           DECIMAL(15,2) NULL COMMENT 'Csak inbound.view_value joggal olvasható',
    value_currency         CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NULL,
    unadvised_item_id      BIGINT UNSIGNED AS (IF(origin = 'UNADVISED', item_id, NULL)) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inbound_lines_purchase_line (package_id, purchase_order_number, purchase_order_line),
    UNIQUE KEY uq_inbound_lines_unadvised_item (package_id, unadvised_item_id),
    UNIQUE KEY uq_inbound_lines_item (id, package_id, owner_id, item_id),
    KEY ix_inbound_lines_package (package_id, owner_id),
    KEY ix_inbound_lines_item (owner_id, item_id),
    CONSTRAINT fk_inbound_lines_package FOREIGN KEY (package_id, owner_id)
        REFERENCES inbound_packages (id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_lines_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_lines_origin CHECK (
        (origin = 'ADVISED' AND purchase_order_number IS NOT NULL AND purchase_order_line IS NOT NULL
            AND expected_quantity > 0)
        OR (origin = 'UNADVISED' AND purchase_order_number IS NULL AND purchase_order_line IS NULL
            AND expected_quantity = 0)
    ),
    CONSTRAINT ck_inbound_lines_quantities CHECK (
        received_quantity >= 0 AND damaged_quantity >= 0 AND on_hold_quantity >= 0
        AND damaged_quantity <= received_quantity
        AND on_hold_quantity <= received_quantity - damaged_quantity
        AND count_pending_quantity BETWEEN 0 AND received_quantity
    ),
    CONSTRAINT ck_inbound_lines_value CHECK (
        (value_amount IS NULL) = (value_currency IS NULL)
        AND (value_amount IS NULL OR value_amount >= 0)
        AND (value_currency IS NULL OR REGEXP_LIKE(value_currency, '^[A-Z]{3}$'))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

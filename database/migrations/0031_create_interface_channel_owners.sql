-- A csatornán engedélyezett tulajdonosok. Az external_code a fájlban álló beszállító-azonosító:
-- ez adja a kolli tulajdonosát. A customer_number a mi azonosítónk a beszállítónál, ha ellenőrizzük.
CREATE TABLE interface_channel_owners (
    channel_id      BIGINT UNSIGNED NOT NULL,
    owner_id        BIGINT UNSIGNED NOT NULL,
    external_code   VARCHAR(64) COLLATE utf8mb4_0900_bin NOT NULL,
    customer_number VARCHAR(64) COLLATE utf8mb4_0900_bin NULL,
    PRIMARY KEY (channel_id, owner_id),
    UNIQUE KEY uq_interface_channel_owners_code (channel_id, external_code),
    KEY ix_interface_channel_owners_owner (owner_id),
    CONSTRAINT fk_interface_channel_owners_channel FOREIGN KEY (channel_id)
        REFERENCES interface_channels (id) ON DELETE RESTRICT,
    CONSTRAINT fk_interface_channel_owners_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT,
    CONSTRAINT ck_interface_channel_owners_code CHECK (external_code <> '' AND external_code = TRIM(external_code)),
    CONSTRAINT ck_interface_channel_owners_customer CHECK (
        customer_number IS NULL OR (customer_number <> '' AND customer_number = TRIM(customer_number))
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

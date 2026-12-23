-- Cikk és standard tárhely tartós kapcsolata. A location_type állandó, így az idegen kulcs
-- csak STORAGE típusú, ugyanahhoz a tulajdonoshoz tartozó helyet fogad el.
CREATE TABLE location_assignments (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id      BIGINT UNSIGNED NOT NULL,
    item_id       BIGINT UNSIGNED NOT NULL,
    location_id   BIGINT UNSIGNED NOT NULL,
    location_type VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS ('STORAGE') STORED NOT NULL,
    created_by    BIGINT UNSIGNED NOT NULL,
    created_at    DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_location_assignments_item (owner_id, item_id),
    UNIQUE KEY uq_location_assignments_location (location_id),
    KEY ix_location_assignments_location_owner (location_id, owner_id, location_type),
    KEY ix_location_assignments_created_by (created_by),
    CONSTRAINT fk_location_assignments_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_location_assignments_location FOREIGN KEY (location_id, owner_id, location_type)
        REFERENCES locations (id, owner_id, type) ON DELETE RESTRICT,
    CONSTRAINT fk_location_assignments_created_by FOREIGN KEY (created_by)
        REFERENCES users (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

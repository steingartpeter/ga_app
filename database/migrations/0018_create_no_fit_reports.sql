-- „Nem fér el” jelzés. Cikkenként egy nyitott lehet: az open_item_id lezárt jelzésnél NULL.
CREATE TABLE no_fit_reports (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    owner_id              BIGINT UNSIGNED NOT NULL,
    item_id               BIGINT UNSIGNED NOT NULL,
    receiving_location_id BIGINT UNSIGNED NOT NULL,
    standard_location_id  BIGINT UNSIGNED NOT NULL,
    quantity              INT NOT NULL,
    status                VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'OPEN',
    reported_by           BIGINT UNSIGNED NOT NULL,
    reported_at           DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    closed_by             BIGINT UNSIGNED NULL,
    closed_at             DATETIME(3) NULL,
    open_item_id          BIGINT UNSIGNED AS (IF(status = 'OPEN', item_id, NULL)) VIRTUAL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_no_fit_reports_open_item (open_item_id),
    UNIQUE KEY uq_no_fit_reports_item (id, owner_id, item_id),
    KEY ix_no_fit_reports_item (owner_id, item_id),
    KEY ix_no_fit_reports_status (status, reported_at),
    KEY ix_no_fit_reports_receiving (receiving_location_id),
    KEY ix_no_fit_reports_standard (standard_location_id),
    KEY ix_no_fit_reports_reported_by (reported_by),
    KEY ix_no_fit_reports_closed_by (closed_by),
    CONSTRAINT fk_no_fit_reports_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_no_fit_reports_receiving FOREIGN KEY (receiving_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_no_fit_reports_standard FOREIGN KEY (standard_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_no_fit_reports_reported_by FOREIGN KEY (reported_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_no_fit_reports_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_no_fit_reports_quantity CHECK (quantity > 0),
    CONSTRAINT ck_no_fit_reports_locations CHECK (receiving_location_id <> standard_location_id),
    CONSTRAINT ck_no_fit_reports_status CHECK (status IN ('OPEN', 'RESOLVED', 'CANCELLED')),
    CONSTRAINT ck_no_fit_reports_closed CHECK (
        (status = 'OPEN') = (closed_at IS NULL) AND (status = 'OPEN') = (closed_by IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

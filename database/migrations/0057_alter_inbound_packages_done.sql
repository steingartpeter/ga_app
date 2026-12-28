-- A kolli átvételi zónája, és a kipakolás lezárása (DONE).
-- Az átállás előtt átvett kolli zónája ismeretlen, ezért az oszlop üres lehet; új átvételnél a szolgáltatás kötelezővé
-- teszi. Az arrived_zone_type a kipakolásra váró kolli zónájának típusát rögzíti, kész kollinál NULL.
ALTER TABLE inbound_packages
    ADD COLUMN zone_location_id BIGINT UNSIGNED NULL AFTER arrived_at,
    ADD COLUMN done_by BIGINT UNSIGNED NULL AFTER zone_location_id,
    ADD COLUMN done_at DATETIME(3) NULL AFTER done_by,
    ADD COLUMN arrived_zone_type VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS (
        IF(status = 'ARRIVED', 'RECEIVING', NULL)
    ) STORED,
    ADD KEY ix_inbound_packages_status (status, arrived_at),
    ADD KEY ix_inbound_packages_zone (zone_location_id, arrived_zone_type),
    ADD KEY ix_inbound_packages_done_by (done_by),
    ADD CONSTRAINT fk_inbound_packages_zone FOREIGN KEY (zone_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_inbound_packages_zone_type FOREIGN KEY (zone_location_id, arrived_zone_type)
        REFERENCES locations (id, type) ON DELETE RESTRICT,
    ADD CONSTRAINT fk_inbound_packages_done_by FOREIGN KEY (done_by) REFERENCES users (id) ON DELETE RESTRICT,
    DROP CHECK ck_inbound_packages_status,
    ADD CONSTRAINT ck_inbound_packages_status CHECK (status IN ('EXPECTED', 'ARRIVED', 'DONE')),
    DROP CHECK ck_inbound_packages_arrived,
    ADD CONSTRAINT ck_inbound_packages_arrived CHECK (
        (status <> 'EXPECTED') = (arrived_at IS NOT NULL) AND (status <> 'EXPECTED') = (arrived_by IS NOT NULL)
        AND (status <> 'EXPECTED' OR zone_location_id IS NULL)
    ),
    ADD CONSTRAINT ck_inbound_packages_done CHECK (
        (status = 'DONE') = (done_at IS NOT NULL) AND (status = 'DONE') = (done_by IS NOT NULL)
    );

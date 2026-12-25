-- Átvételkor talált, a törzsben nem szereplő áru jelzése. Nyitott jelzés mellett az avizó nem zárható le.
CREATE TABLE inbound_unknown_goods (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    notice_id       BIGINT UNSIGNED NOT NULL,
    owner_id        BIGINT UNSIGNED NOT NULL,
    package_id      BIGINT UNSIGNED NULL,
    description     VARCHAR(500) NOT NULL,
    quantity        INT NOT NULL,
    status          VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'OPEN',
    reported_by     BIGINT UNSIGNED NOT NULL,
    reported_at     DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    resolved_by     BIGINT UNSIGNED NULL,
    resolved_at     DATETIME(3) NULL,
    resolution_note VARCHAR(500) NULL,
    PRIMARY KEY (id),
    KEY ix_inbound_unknown_goods_notice (notice_id, owner_id, status),
    KEY ix_inbound_unknown_goods_package (package_id, notice_id, owner_id),
    KEY ix_inbound_unknown_goods_status (status, reported_at),
    KEY ix_inbound_unknown_goods_reported_by (reported_by),
    KEY ix_inbound_unknown_goods_resolved_by (resolved_by),
    CONSTRAINT fk_inbound_unknown_goods_notice FOREIGN KEY (notice_id, owner_id)
        REFERENCES inbound_notices (id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_unknown_goods_package FOREIGN KEY (package_id, notice_id, owner_id)
        REFERENCES inbound_packages (id, notice_id, owner_id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_unknown_goods_reported_by FOREIGN KEY (reported_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_inbound_unknown_goods_resolved_by FOREIGN KEY (resolved_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_inbound_unknown_goods_description CHECK (TRIM(description) <> ''),
    CONSTRAINT ck_inbound_unknown_goods_quantity CHECK (quantity > 0),
    CONSTRAINT ck_inbound_unknown_goods_status CHECK (
        (status = 'OPEN' AND resolved_by IS NULL AND resolved_at IS NULL AND resolution_note IS NULL)
        OR (status = 'RESOLVED' AND resolved_by IS NOT NULL AND resolved_at IS NOT NULL
            AND resolution_note IS NOT NULL AND TRIM(resolution_note) <> '')
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

-- Kétlépéses áthelyezés, zárolás és feloldás feladata.
-- A generált open_* oszlopok lezárt feladatnál NULL értékűek, ezért csak a nyitott feladatra
-- adnak egyediséget, illetve csak addig rögzítik a forrás- és célhely típusát.
-- A helyek tulajdonosát itt idegen kulcs nem ellenőrizheti: a célhelyé indításkor még NULL,
-- a forráshelyé pedig az igazolásban a feladat lezárása előtt válik NULL értékűvé.
CREATE TABLE transfer_tasks (
    id                          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    task_type                   VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    owner_id                    BIGINT UNSIGNED NOT NULL,
    item_id                     BIGINT UNSIGNED NOT NULL,
    source_location_id          BIGINT UNSIGNED NOT NULL,
    target_location_id          BIGINT UNSIGNED NOT NULL,
    previous_target_location_id BIGINT UNSIGNED NULL COMMENT 'Lecserélt célhely, amíg a dolgozó nem igazolta, hogy üres',
    source_stock_status         VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    target_stock_status         VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    quantity                    INT NOT NULL,
    found_quantity              INT NULL COMMENT 'A dolgozó által jelzett, eltérő darabszám',
    status                      VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'PENDING',
    no_fit_report_id            BIGINT UNSIGNED NULL,
    putaway_operation_id        BIGINT UNSIGNED NULL,
    outstanding_location_id     BIGINT UNSIGNED NULL COMMENT 'Ahol a kivételesen betárolt áru fizikailag még áll',
    outstanding_quantity        INT NULL,
    started_by                  BIGINT UNSIGNED NOT NULL,
    started_at                  DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    executor_id                 BIGINT UNSIGNED NULL,
    picked_up_at                DATETIME(3) NULL,
    closed_by                   BIGINT UNSIGNED NULL,
    closed_at                   DATETIME(3) NULL,
    open_full_item_id           BIGINT UNSIGNED AS (
        IF(task_type = 'FULL' AND status IN ('PENDING', 'IN_PROGRESS'), item_id, NULL)
    ) VIRTUAL,
    open_full_target_id         BIGINT UNSIGNED AS (
        IF(task_type = 'FULL' AND status IN ('PENDING', 'IN_PROGRESS'), target_location_id, NULL)
    ) VIRTUAL,
    open_source_type            VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS (
        CASE WHEN status NOT IN ('PENDING', 'IN_PROGRESS') THEN NULL
             WHEN task_type = 'FULL' THEN 'STORAGE'
             WHEN task_type = 'UNBLOCK' THEN 'BLOCKED'
             ELSE NULL END
    ) STORED,
    open_target_type            VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS (
        CASE WHEN status NOT IN ('PENDING', 'IN_PROGRESS') THEN NULL
             WHEN task_type = 'BLOCK' THEN 'BLOCKED'
             ELSE 'STORAGE' END
    ) STORED,
    PRIMARY KEY (id),
    UNIQUE KEY uq_transfer_tasks_open_full_item (open_full_item_id),
    UNIQUE KEY uq_transfer_tasks_open_full_target (open_full_target_id),
    KEY ix_transfer_tasks_status (status, started_at),
    KEY ix_transfer_tasks_item (owner_id, item_id),
    KEY ix_transfer_tasks_source (source_location_id, open_source_type),
    KEY ix_transfer_tasks_target (target_location_id, open_target_type),
    KEY ix_transfer_tasks_previous_target (previous_target_location_id),
    KEY ix_transfer_tasks_outstanding (outstanding_location_id),
    KEY ix_transfer_tasks_report (no_fit_report_id, owner_id, item_id),
    KEY ix_transfer_tasks_putaway (putaway_operation_id, owner_id, item_id, outstanding_quantity),
    KEY ix_transfer_tasks_started_by (started_by),
    KEY ix_transfer_tasks_executor (executor_id, status),
    KEY ix_transfer_tasks_closed_by (closed_by),
    CONSTRAINT fk_transfer_tasks_item FOREIGN KEY (owner_id, item_id)
        REFERENCES items (owner_id, id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_source FOREIGN KEY (source_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_source_type FOREIGN KEY (source_location_id, open_source_type)
        REFERENCES locations (id, type) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_target FOREIGN KEY (target_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_target_type FOREIGN KEY (target_location_id, open_target_type)
        REFERENCES locations (id, type) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_previous_target FOREIGN KEY (previous_target_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_outstanding FOREIGN KEY (outstanding_location_id)
        REFERENCES locations (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_report FOREIGN KEY (no_fit_report_id, owner_id, item_id)
        REFERENCES no_fit_reports (id, owner_id, item_id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_putaway
        FOREIGN KEY (putaway_operation_id, owner_id, item_id, outstanding_quantity)
        REFERENCES stock_operations (id, owner_id, item_id, quantity) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_started_by FOREIGN KEY (started_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_executor FOREIGN KEY (executor_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_transfer_tasks_closed_by FOREIGN KEY (closed_by) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT ck_transfer_tasks_type CHECK (task_type IN ('FULL', 'BLOCK', 'UNBLOCK')),
    CONSTRAINT ck_transfer_tasks_status CHECK (status IN ('PENDING', 'IN_PROGRESS', 'COMPLETED', 'CANCELLED')),
    CONSTRAINT ck_transfer_tasks_quantity CHECK (quantity > 0),
    CONSTRAINT ck_transfer_tasks_locations CHECK (source_location_id <> target_location_id),
    CONSTRAINT ck_transfer_tasks_previous_target CHECK (
        previous_target_location_id IS NULL
        OR (task_type = 'FULL' AND status = 'IN_PROGRESS'
            AND previous_target_location_id NOT IN (source_location_id, target_location_id))
    ),
    CONSTRAINT ck_transfer_tasks_stock_status CHECK (
        source_stock_status IN ('AVAILABLE', 'DAMAGED', 'ON_HOLD')
        AND target_stock_status IN ('AVAILABLE', 'DAMAGED', 'ON_HOLD')
        AND (task_type <> 'FULL' OR (source_stock_status = 'AVAILABLE' AND target_stock_status = 'AVAILABLE'))
        AND (task_type <> 'BLOCK' OR target_stock_status <> 'AVAILABLE')
        AND (task_type <> 'UNBLOCK' OR (source_stock_status <> 'AVAILABLE' AND target_stock_status = 'AVAILABLE'))
    ),
    CONSTRAINT ck_transfer_tasks_found_quantity CHECK (
        found_quantity IS NULL OR (status = 'COMPLETED' AND found_quantity >= 0 AND found_quantity <> quantity)
    ),
    CONSTRAINT ck_transfer_tasks_exception CHECK (
        (no_fit_report_id IS NULL) = (putaway_operation_id IS NULL)
        AND (no_fit_report_id IS NULL) = (outstanding_location_id IS NULL)
        AND (no_fit_report_id IS NULL) = (outstanding_quantity IS NULL)
        AND (no_fit_report_id IS NULL OR (task_type = 'FULL' AND outstanding_quantity <= quantity))
    ),
    CONSTRAINT ck_transfer_tasks_executor CHECK (
        (executor_id IS NULL) = (picked_up_at IS NULL)
        AND (status <> 'PENDING' OR executor_id IS NULL)
        AND (status NOT IN ('IN_PROGRESS', 'COMPLETED') OR executor_id IS NOT NULL)
    ),
    CONSTRAINT ck_transfer_tasks_closed CHECK (
        (status IN ('PENDING', 'IN_PROGRESS')) = (closed_at IS NULL)
        AND (status IN ('PENDING', 'IN_PROGRESS')) = (closed_by IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

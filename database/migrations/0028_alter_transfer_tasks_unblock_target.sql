-- unblock_to_new_part: standard hely nélküli cikk feloldása NEW_PART helyre megy (spec-01, 3.7).
ALTER TABLE transfer_tasks
    ADD COLUMN unblock_to_new_part TINYINT(1) NOT NULL DEFAULT 0 AFTER target_stock_status,
    MODIFY COLUMN open_target_type VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin AS (
        CASE WHEN status NOT IN ('PENDING', 'IN_PROGRESS') THEN NULL
             WHEN task_type = 'BLOCK' THEN 'BLOCKED'
             WHEN unblock_to_new_part = 1 THEN 'NEW_PART'
             ELSE 'STORAGE' END
    ) STORED,
    ADD CONSTRAINT ck_transfer_tasks_unblock_to_new_part CHECK (
        unblock_to_new_part = 0 OR (unblock_to_new_part = 1 AND task_type = 'UNBLOCK')
    );

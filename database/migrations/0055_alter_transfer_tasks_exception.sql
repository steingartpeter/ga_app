-- A jelzésből indult áthelyezésnek nincs többé kivételes betárolása és kint lévő mennyisége (spec-01, 3.3). A három
-- oszlop csak a korábban lezárt feladatok előzményeként marad meg.
-- Hiba esetén: a korábbi folyamat szerint indított, még nyitott áthelyezés van. Az átállás előtt a korábbi programváltozattal igazolni kell. Adat nem változott.
ALTER TABLE transfer_tasks
    DROP CHECK ck_transfer_tasks_exception,
    ADD CONSTRAINT ck_transfer_tasks_report CHECK (no_fit_report_id IS NULL OR task_type = 'FULL'),
    ADD CONSTRAINT ck_transfer_tasks_exception CHECK (
        (putaway_operation_id IS NULL) = (outstanding_location_id IS NULL)
        AND (putaway_operation_id IS NULL) = (outstanding_quantity IS NULL)
        AND (putaway_operation_id IS NULL
            OR (no_fit_report_id IS NOT NULL AND outstanding_quantity <= quantity
                AND status IN ('COMPLETED', 'CANCELLED')))
    );

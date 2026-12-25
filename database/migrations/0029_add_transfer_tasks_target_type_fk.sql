ALTER TABLE transfer_tasks
    ADD CONSTRAINT fk_transfer_tasks_target_type FOREIGN KEY (target_location_id, open_target_type)
        REFERENCES locations (id, type) ON DELETE RESTRICT;

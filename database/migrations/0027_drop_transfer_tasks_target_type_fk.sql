-- A feloldás célja NEW_PART hely is lehet (0028); a generált oszlop cseréjéhez az idegen kulcsot le kell venni.
ALTER TABLE transfer_tasks DROP FOREIGN KEY fk_transfer_tasks_target_type;

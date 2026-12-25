-- NEW_PART helyen, ahogy STORAGE helyen is, csak AVAILABLE készlet állhat.
ALTER TABLE stock
    DROP CHECK ck_stock_status_by_type,
    ADD CONSTRAINT ck_stock_status_by_type CHECK (
        (location_type NOT IN ('STORAGE', 'NEW_PART') OR stock_status = 'AVAILABLE')
        AND (location_type <> 'BLOCKED' OR stock_status <> 'AVAILABLE')
    );

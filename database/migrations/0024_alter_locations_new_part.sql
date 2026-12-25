-- NEW_PART zóna: standard hely nélküli cikk áruja itt vár a trouble shooterre (spec-01, 3.8).
ALTER TABLE locations
    DROP CHECK ck_locations_type,
    ADD CONSTRAINT ck_locations_type CHECK (
        type IN ('RECEIVING', 'NEW_PART', 'STORAGE', 'PACKING', 'SHIPPING', 'BLOCKED')
    );

-- Egy darab mérete és súlya; a standard hely kijelöléséig üres, utána együtt kitöltött.
ALTER TABLE items
    ADD COLUMN length_mm INT UNSIGNED NULL AFTER barcode,
    ADD COLUMN width_mm  INT UNSIGNED NULL AFTER length_mm,
    ADD COLUMN height_mm INT UNSIGNED NULL AFTER width_mm,
    ADD COLUMN weight_g  INT UNSIGNED NULL AFTER height_mm,
    ADD CONSTRAINT ck_items_dimensions CHECK (
        (length_mm IS NULL AND width_mm IS NULL AND height_mm IS NULL AND weight_g IS NULL)
        OR (length_mm IS NOT NULL AND width_mm IS NOT NULL AND height_mm IS NOT NULL AND weight_g IS NOT NULL
            AND length_mm > 0 AND width_mm > 0 AND height_mm > 0 AND weight_g > 0)
    );

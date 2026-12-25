-- A letöltött, de a távoli mappából még el nem távolított fájl lenyomata. Amíg a fájl változatlan, csak az
-- eltávolítása ismétlődik: újraletöltve ismételt beküldésnek számítana. NULL: csak látott, le nem töltött fájl.
ALTER TABLE interface_remote_files
    ADD COLUMN sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER modified_at,
    ADD CONSTRAINT ck_interface_remote_files_sha256 CHECK (sha256 IS NULL OR REGEXP_LIKE(sha256, '^[0-9a-f]{64}$'));

-- Készlettulajdonosok (megbízók).
CREATE TABLE owners (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code       VARCHAR(32) COLLATE utf8mb4_0900_as_ci NOT NULL,
    name       VARCHAR(190) NOT NULL,
    status     VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ACTIVE',
    created_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_owners_code (code),
    CONSTRAINT ck_owners_code CHECK (code <> '' AND code = TRIM(code)),
    CONSTRAINT ck_owners_status CHECK (status IN ('ACTIVE', 'INACTIVE'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

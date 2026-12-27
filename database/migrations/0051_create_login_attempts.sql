-- Belépési számláló (spec-03, 3.2), lenyomatonként egy sor. A név és a cím csak kulcsolt lenyomatként szerepel, mert a
-- név helyére tévedésből jelszó is kerülhet. A cím korlátja bármely 15 percre szól, ezért ott a hibák ideje is kell
-- (ezredmásodperc, legfeljebb 30 elem). A régi sorok törölhetők.
CREATE TABLE login_attempts (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    key_type        VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    key_hash        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    failed_count    INT NOT NULL DEFAULT 0,
    failure_times   JSON NULL,
    last_failure_at DATETIME(3) NOT NULL,
    locked_until    DATETIME(3) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_login_attempts_key (key_hash),
    KEY ix_login_attempts_last_failure (last_failure_at),
    CONSTRAINT ck_login_attempts_type CHECK (key_type IN ('USERNAME', 'ADDRESS')),
    CONSTRAINT ck_login_attempts_count CHECK (failed_count >= 0),
    CONSTRAINT ck_login_attempts_lock CHECK (locked_until IS NULL OR key_type = 'USERNAME'),
    CONSTRAINT ck_login_attempts_times CHECK (failure_times IS NULL OR key_type = 'ADDRESS')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

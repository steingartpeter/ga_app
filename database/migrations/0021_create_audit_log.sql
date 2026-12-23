-- Műveleti napló, csak bővíthető. A user_id és az owner_id NULL lehet: rendszerfolyamatnak
-- és sikertelen belépésnek nincs felhasználója, az általános műveletnek nincs tulajdonosa.
CREATE TABLE audit_log (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    occurred_at DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    user_id     BIGINT UNSIGNED NULL,
    owner_id    BIGINT UNSIGNED NULL,
    action      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_type VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    entity_id   BIGINT UNSIGNED NULL,
    request_id  CHAR(36) CHARACTER SET ascii COLLATE ascii_general_ci NULL,
    old_values  JSON NULL,
    new_values  JSON NULL,
    PRIMARY KEY (id),
    KEY ix_audit_log_time (occurred_at),
    KEY ix_audit_log_entity (entity_type, entity_id),
    KEY ix_audit_log_owner_time (owner_id, occurred_at),
    KEY ix_audit_log_user_time (user_id, occurred_at),
    CONSTRAINT fk_audit_log_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_audit_log_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

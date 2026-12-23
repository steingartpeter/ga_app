-- Mely tulajdonosok adatait láthatja a felhasználó (owner_user szerepkör).
CREATE TABLE user_owners (
    user_id  BIGINT UNSIGNED NOT NULL,
    owner_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (user_id, owner_id),
    KEY ix_user_owners_owner (owner_id),
    CONSTRAINT fk_user_owners_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT,
    CONSTRAINT fk_user_owners_owner FOREIGN KEY (owner_id) REFERENCES owners (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

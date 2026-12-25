-- A STABLE_SIZE módszer emlékezete: a távoli fájl előző futáskor látott mérete és módosítási ideje.
CREATE TABLE interface_remote_files (
    channel_id  BIGINT UNSIGNED NOT NULL,
    remote_name VARCHAR(255) COLLATE utf8mb4_0900_bin NOT NULL,
    size_bytes  BIGINT UNSIGNED NOT NULL,
    modified_at DATETIME NOT NULL,
    seen_at     DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (channel_id, remote_name),
    CONSTRAINT fk_interface_remote_files_channel FOREIGN KEY (channel_id)
        REFERENCES interface_channels (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

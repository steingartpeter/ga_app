-- Fájlcsatornák. Titok nincs a táblában: a secret_key a config/local.php kulcsának neve.
-- SFTP csak rögzített kiszolgálókulccsal használható; titkosítatlan FTP nem vehető fel.
CREATE TABLE interface_channels (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code                     VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name                     VARCHAR(190) NOT NULL,
    direction                VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    format                   VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    transport                VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    host                     VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    port                     SMALLINT UNSIGNED NULL,
    username                 VARCHAR(190) NULL,
    secret_key               VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    host_key_fingerprint     VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    directory                VARCHAR(500) COLLATE utf8mb4_0900_bin NOT NULL,
    file_pattern             VARCHAR(190) COLLATE utf8mb4_0900_bin NULL COMMENT 'A kész fájl nevének mintája',
    completeness             VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
    after_download           VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NULL,
    remote_archive_directory VARCHAR(500) COLLATE utf8mb4_0900_bin NULL,
    is_active                TINYINT(1) NOT NULL DEFAULT 1,
    created_at               DATETIME(3) NOT NULL DEFAULT (UTC_TIMESTAMP(3)),
    PRIMARY KEY (id),
    UNIQUE KEY uq_interface_channels_code (code),
    CONSTRAINT ck_interface_channels_code CHECK (code <> '' AND code = TRIM(code)),
    CONSTRAINT ck_interface_channels_format CHECK (
        (direction = 'INBOUND' AND format = 'COLLI_LIST')
        OR (direction = 'OUTBOUND' AND format = 'RECEIPT_FEEDBACK')
    ),
    CONSTRAINT ck_interface_channels_transport CHECK (transport IN ('LOCAL', 'SFTP', 'FTPS')),
    CONSTRAINT ck_interface_channels_remote CHECK (
        transport = 'LOCAL' OR (host IS NOT NULL AND username IS NOT NULL AND secret_key IS NOT NULL)
    ),
    CONSTRAINT ck_interface_channels_host_key CHECK (transport <> 'SFTP' OR host_key_fingerprint IS NOT NULL),
    CONSTRAINT ck_interface_channels_inbound CHECK (
        (direction = 'INBOUND' AND file_pattern IS NOT NULL AND completeness IS NOT NULL AND after_download IS NOT NULL
            AND completeness IN ('RENAME', 'STABLE_SIZE') AND after_download IN ('DELETE', 'ARCHIVE'))
        OR (direction = 'OUTBOUND' AND completeness IS NULL AND after_download IS NULL)
    ),
    CONSTRAINT ck_interface_channels_archive CHECK (
        after_download IS NULL OR after_download <> 'ARCHIVE' OR remote_archive_directory IS NOT NULL
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_hu_0900_ai_ci;

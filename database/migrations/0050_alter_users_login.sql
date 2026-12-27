-- Belépés és jelszókezelés (spec-03, 5.). A security_version a jelszó, a szerepkör, a tulajdonos és az állapot
-- változásakor nő, és minden korábbi munkamenetet érvénytelenít. A row_version az adatlap változatszáma: ebből derül ki,
-- hogy két admin egyszerre szerkesztette (AC-109).
ALTER TABLE users
    ADD COLUMN password_is_temporary TINYINT(1) NOT NULL DEFAULT 0 AFTER password_hash,
    ADD COLUMN password_expires_at DATETIME(3) NULL AFTER password_is_temporary,
    ADD COLUMN security_version INT NOT NULL DEFAULT 1 AFTER password_expires_at,
    ADD COLUMN row_version INT NOT NULL DEFAULT 1 AFTER security_version,
    ADD COLUMN last_login_at DATETIME(3) NULL AFTER row_version,
    ADD CONSTRAINT ck_users_password_is_temporary CHECK (password_is_temporary IN (0, 1)),
    ADD CONSTRAINT ck_users_password_expiry CHECK ((password_is_temporary = 1) = (password_expires_at IS NOT NULL)),
    ADD CONSTRAINT ck_users_versions CHECK (security_version >= 1 AND row_version >= 1);

-- Adatbázis és a két külön adatbázis-felhasználó létrehozása.
-- MySQL-rendszergazda futtatja, egyszer, a migrációk ELŐTT.
--
-- A szerver véletlen jelszót generál, és egyetlen alkalommal kiírja. A jelszavak a nem
-- verziózott config/local.php fájlba kerülnek. Más adatbázis- vagy felhasználónév, illetve
-- külön adatbázisgép esetén a neveket itt és a 02_app_grants.sql fájlban is át kell írni.

CREATE DATABASE IF NOT EXISTS ga_app CHARACTER SET utf8mb4 COLLATE utf8mb4_hu_0900_ai_ci;

-- Csak a bin/migrate.php használja.
CREATE USER 'ga_app_migrator'@'localhost' IDENTIFIED BY RANDOM PASSWORD;
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
    ON ga_app.* TO 'ga_app_migrator'@'localhost';

-- A webalkalmazás és a cron-folyamatok felhasználója. Jogait a 02_app_grants.sql adja meg.
CREATE USER 'ga_app_app'@'localhost' IDENTIFIED BY RANDOM PASSWORD;

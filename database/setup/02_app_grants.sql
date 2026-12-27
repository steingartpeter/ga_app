-- Az alkalmazás-felhasználó táblaszintű jogai.
-- MySQL-rendszergazda futtatja a migrációk UTÁN, és minden új tábla után újra; megismételhető.
--
-- Adatbázisszintű (ga_app.*) jogot az alkalmazás-felhasználó NEM kaphat: az a naplótáblákra
-- is érvényes lenne, és táblaszinten nem vonható vissza.
-- A schema_migrations táblára szándékosan nincs joga.

-- Törzsadat: nincs DELETE, a rekord inaktiválódik.
GRANT SELECT, INSERT, UPDATE ON ga_app.owners TO 'ga_app_app'@'localhost';
-- A felhasználónév, az azonosító és a felvétel ideje nem írható át. A REVOKE a korábbi, bővebb jogot vonja vissza. Az
-- oszlopszintű UPDATE a SELECT … FOR UPDATE zároláshoz is elég. A users új oszlopával a listát is bővíteni kell.
REVOKE IF EXISTS UPDATE ON ga_app.users FROM 'ga_app_app'@'localhost';
GRANT SELECT, INSERT,
    UPDATE (display_name, password_hash, password_is_temporary, password_expires_at, status, security_version,
            row_version, last_login_at)
    ON ga_app.users TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.items TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.locations TO 'ga_app_app'@'localhost';

-- A szerepkörök és jogosultságok csak migrációval változnak.
GRANT SELECT ON ga_app.roles TO 'ga_app_app'@'localhost';
GRANT SELECT ON ga_app.permissions TO 'ga_app_app'@'localhost';
GRANT SELECT ON ga_app.role_permissions TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, DELETE ON ga_app.user_roles TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, DELETE ON ga_app.user_owners TO 'ga_app_app'@'localhost';

-- Belépési számláló: siker és feloldás után a sor törlődik, a régi sorok takaríthatók.
GRANT SELECT, INSERT, UPDATE, DELETE ON ga_app.login_attempts TO 'ga_app_app'@'localhost';

-- Készlet és összerendelés: a nullás készletsor és a felbontott összerendelés törlődik.
GRANT SELECT, INSERT, UPDATE, DELETE ON ga_app.stock TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON ga_app.location_assignments TO 'ga_app_app'@'localhost';

-- Feladatok és kérések.
-- A lezárt kérés azonosítója nem írható át, csak az eredménye tölthető ki. A REVOKE a korábban
-- kiadott, bővebb jogot vonja vissza; új telepítésnél hatástalan.
REVOKE IF EXISTS UPDATE ON ga_app.processed_requests FROM 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE (response) ON ga_app.processed_requests TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.no_fit_reports TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.transfer_tasks TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.count_requests TO 'ga_app_app'@'localhost';

-- Fájlcsatornák és beérkeztetés. Az avizó, a számla és a szállítmány nem törölhető: a visszavont is foglalja a számát.
GRANT SELECT, INSERT, UPDATE ON ga_app.interface_channels TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON ga_app.interface_channel_owners TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE, DELETE ON ga_app.interface_remote_files TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.inbound_files TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.inbound_notices TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.inbound_packages TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.inbound_lines TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.inbound_receipts TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.inbound_unknown_goods TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT, UPDATE ON ga_app.outbox_messages TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.inbound_shipments TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.inbound_invoices TO 'ga_app_app'@'localhost';

-- Naplók: csak bővíthetők.
GRANT SELECT, INSERT ON ga_app.stock_operations TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.stock_movements TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.audit_log TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.inbound_file_errors TO 'ga_app_app'@'localhost';
GRANT SELECT, INSERT ON ga_app.inbound_receipt_lines TO 'ga_app_app'@'localhost';

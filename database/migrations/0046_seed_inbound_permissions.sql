-- Forrás: docs/spec-01-alapmodulok.md és docs/spec-02-beerkeztetes.md, 2. szakasz.
INSERT INTO permissions (code, name) VALUES
    ('item.manage_all', 'Minden tulajdonos cikkeinek karbantartása és kivezetése'),
    ('assignment.create', 'Új cikk méreteinek rögzítése és standard helyének kijelölése'),
    ('inbound.authorize', 'Avizó nélküli áru engedélyezése'),
    ('inbound.resolve', 'Beérkezési eltérés lezárása, átvétel javítása, avizó visszavonása'),
    ('inbound.view_value', 'Beérkezési tételek értékének olvasása'),
    ('interface.manage', 'Fájlcsatornák, hibás fájlok és kimenő küldések kezelése');

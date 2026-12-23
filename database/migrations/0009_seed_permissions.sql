-- Forrás: docs/spec-01-alapmodulok.md, 2. szakasz.
INSERT INTO permissions (code, name) VALUES
    ('owner.manage', 'Tulajdonosok karbantartása'),
    ('item.manage', 'Cikkek karbantartása és kivezetése'),
    ('location.manage', 'Tárhelyek karbantartása'),
    ('putaway.confirm', 'Betárolás igazolása'),
    ('putaway.report', '„Nem fér el” jelzés'),
    ('putaway.resolve', 'Lehetetlen betárolás igazolása'),
    ('transfer.start', 'Áthelyezés indítása'),
    ('transfer.manage', 'Áthelyezés módosítása és lemondása'),
    ('transfer.confirm', 'Áthelyezés végrehajtása és igazolása'),
    ('assignment.release', 'Összerendelés felbontása'),
    ('stock.block', 'Áru zárolása és feloldása'),
    ('location.lock', 'Tárhely lezárása'),
    ('stock.scrap', 'Selejtezés'),
    ('stock.view', 'Saját tulajdonos készletének olvasása'),
    ('stock.view_all', 'Minden tulajdonos készletének olvasása');

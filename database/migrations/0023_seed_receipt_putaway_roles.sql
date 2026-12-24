-- Átvétel és betárolás a raktári dolgozónak és minden nála magasabb jogú szerepkörnek.
-- A dolgozó betárolási és jelzési joga már a 0010 migrációban szerepel.
-- LEFT JOIN: elgépelt kód NULL azonosítót ad, ezért a migráció hibára fut.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM (
    VALUES
        ROW('warehouse_worker', 'receipt.confirm'),
        ROW('trouble_shooter', 'receipt.confirm'),
        ROW('trouble_shooter', 'putaway.confirm'),
        ROW('trouble_shooter', 'putaway.report'),
        ROW('warehouse_manager', 'receipt.confirm'),
        ROW('warehouse_manager', 'putaway.confirm'),
        ROW('warehouse_manager', 'putaway.report'),
        ROW('admin', 'receipt.confirm'),
        ROW('admin', 'putaway.confirm'),
        ROW('admin', 'putaway.report')
) AS m (role_code, permission_code)
LEFT JOIN roles r ON r.code = m.role_code
LEFT JOIN permissions p ON p.code = m.permission_code;

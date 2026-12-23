-- Forrás: docs/spec-01-alapmodulok.md, 2. szakasz.
-- LEFT JOIN: elgépelt kód NULL azonosítót ad, ezért a migráció hibára fut, és nem hagy ki sort csendben.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM (
    VALUES
        ROW('admin', 'owner.manage'),
        ROW('admin', 'item.manage'),
        ROW('admin', 'location.manage'),
        ROW('admin', 'stock.view_all'),
        ROW('warehouse_worker', 'putaway.confirm'),
        ROW('warehouse_worker', 'putaway.report'),
        ROW('warehouse_worker', 'transfer.confirm'),
        ROW('warehouse_worker', 'stock.view_all'),
        ROW('trouble_shooter', 'putaway.resolve'),
        ROW('trouble_shooter', 'transfer.start'),
        ROW('trouble_shooter', 'transfer.manage'),
        ROW('trouble_shooter', 'assignment.release'),
        ROW('trouble_shooter', 'stock.block'),
        ROW('trouble_shooter', 'location.lock'),
        ROW('trouble_shooter', 'stock.view_all'),
        ROW('warehouse_manager', 'transfer.start'),
        ROW('warehouse_manager', 'transfer.manage'),
        ROW('warehouse_manager', 'stock.block'),
        ROW('warehouse_manager', 'location.lock'),
        ROW('warehouse_manager', 'stock.scrap'),
        ROW('warehouse_manager', 'stock.view_all'),
        ROW('owner_user', 'stock.view'),
        ROW('auditor', 'stock.view_all')
) AS m (role_code, permission_code)
LEFT JOIN roles r ON r.code = m.role_code
LEFT JOIN permissions p ON p.code = m.permission_code;

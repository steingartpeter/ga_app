-- LEFT JOIN: elgépelt kód NULL azonosítót ad, ezért a migráció hibára fut.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM (
    VALUES
        ROW('admin', 'item.manage_all'),
        ROW('admin', 'inbound.view_value'),
        ROW('admin', 'interface.manage'),
        ROW('trouble_shooter', 'assignment.create'),
        ROW('trouble_shooter', 'inbound.authorize'),
        ROW('trouble_shooter', 'inbound.resolve'),
        ROW('warehouse_manager', 'inbound.authorize'),
        ROW('warehouse_manager', 'inbound.resolve'),
        ROW('purchaser', 'item.manage'),
        ROW('purchaser', 'stock.view'),
        ROW('purchaser', 'inbound.view_value'),
        ROW('purchasing_manager', 'item.manage_all'),
        ROW('purchasing_manager', 'stock.view_all'),
        ROW('purchasing_manager', 'inbound.view_value')
) AS m (role_code, permission_code)
LEFT JOIN roles r ON r.code = m.role_code
LEFT JOIN permissions p ON p.code = m.permission_code;

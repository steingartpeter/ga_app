-- LEFT JOIN: elgépelt kód NULL azonosítót ad, ezért a migráció hibára fut.
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM (VALUES ROW('admin', 'user.manage')) AS m (role_code, permission_code)
LEFT JOIN roles r ON r.code = m.role_code
LEFT JOIN permissions p ON p.code = m.permission_code;

-- CSV export is opt-in: only Admin receives access by default.
-- INSERT IGNORE makes this safe to re-run and covers system and custom roles.
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'customers.export', 0 FROM roles WHERE `key` <> 'admin';
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'carriers.export', 0 FROM roles WHERE `key` <> 'admin';
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'shipments.export', 0 FROM roles WHERE `key` <> 'admin';

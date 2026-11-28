-- v1.9.0 Fase 2 (FNCTRL Analytics): reports.view and reports.export are opt-in, same pattern as the
-- .export permissions in 017_export_permissions.sql -- only Admin has access by default; Operator and
-- Viewer start with both explicitly denied. permission_default() in app/core/auth.php already returns
-- false for any 'reports.*' permission for non-admin roles, so this migration is not the only thing
-- standing between Operator/Viewer and the module (the license gate in license_perm_allowed() blocks it
-- independently of any permission, and can never be bypassed by a role or per-user permission override --
-- see app/core/license.php), but it makes the row explicit for every existing role (including custom
-- roles cloned before this permission existed), the same way 017 did for export permissions.
-- INSERT IGNORE makes this safe to re-run and covers system and custom roles.
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'reports.view', 0 FROM roles WHERE `key` <> 'admin';
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'reports.export', 0 FROM roles WHERE `key` <> 'admin';

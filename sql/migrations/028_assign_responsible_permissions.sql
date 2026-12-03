-- v2.2.2: two opt-in permissions for choosing ANOTHER user as the person responsible for an action:
--   shipments.assign_responsible -- "Responsible user" picker when a new CMR is created
--                                   (Shipments group, depends on shipments.create)
--   loading.assign_responsible   -- "Loaded by" picker in the Outbound loading dialogs (single and batch)
--                                   and on the scan confirmation (Loading group, depends on loading.confirm)
-- Until 2.2.1 both pickers were hard-coded to the Admin role. Admin keeps them (Admin always has every
-- permission); Operator, Viewer and every custom role start with both explicitly denied, so behaviour is
-- unchanged until an admin grants them in the role matrix or per user. Without the permission the server
-- always records the signed-in user (resolve_shipment_responsible() in app/core/helpers.php).
-- permission_default() in app/core/auth.php already returns false for '*.assign_responsible' for non-admin
-- roles; this migration makes the row explicit for every existing role, the same way 017 and 026 did.
-- INSERT IGNORE makes this safe to re-run and covers system and custom roles.
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'shipments.assign_responsible', 0 FROM roles WHERE `key` <> 'admin';
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'loading.assign_responsible', 0 FROM roles WHERE `key` <> 'admin';

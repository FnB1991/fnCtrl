-- v2.3.0: security hardening (2.2.2 security review, phase 2 and 3) and the 2.2.2 audit clean-up.
--
-- F-07: a per-user limit on wrong two-step verification codes. Until 2.2.3 the count lived in the PHP session, so a new
--   sign-in reset it. 10 wrong codes now lock two-step verification for that user for 15 minutes (app/core/totp.php).
--   Both columns have defaults, so existing rows are untouched.
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_failed SMALLINT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE users ADD COLUMN IF NOT EXISTS totp_locked_until DATETIME NULL;
--
-- F-04: the forwarded client address (CF-Connecting-IP) is now opt-in through the setting client_ip_header. An existing
--   installation keeps today's behaviour (header trusted from the trusted proxies), so its lockouts and audit addresses
--   do not change on upgrade; the administrator can switch it off in General Settings. A NEW installation runs this
--   migration before its first user exists, so it starts with the safe default (direct connection address).
INSERT IGNORE INTO settings(setting_key,setting_value,description)
SELECT 'client_ip_header','cf-connecting-ip','Forwarded client address header (empty = direct connection)' FROM DUAL WHERE EXISTS(SELECT 1 FROM users);
--
-- F-09: typing a pallet code by hand (no signed label token) is its own permission, loading.manual_entry
--   (depends on loading.confirm). Every role and user override that can confirm loading today keeps manual entry,
--   so nothing changes until an administrator removes it in the role matrix or per user.
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT role_key,'loading.manual_entry',allowed FROM role_permissions WHERE perm='loading.confirm';
INSERT IGNORE INTO user_permissions(user_id,perm,allowed)
SELECT user_id,'loading.manual_entry',allowed FROM user_permissions WHERE perm='loading.confirm';
--
-- Audit bug 9: admin.label_test has had no effect since migration 020 moved the label test to Page setup
--   (admin.page_setup). The orphan rows are removed together with the unused label-test view.
DELETE FROM role_permissions WHERE perm='admin.label_test';
DELETE FROM user_permissions WHERE perm='admin.label_test';

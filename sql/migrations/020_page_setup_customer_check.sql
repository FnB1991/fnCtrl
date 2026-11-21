ALTER TABLE customers ADD COLUMN IF NOT EXISTS vat_number VARCHAR(20) NULL AFTER country_iso;
ALTER TABLE customers ADD COLUMN IF NOT EXISTS verified_at DATETIME NULL AFTER vat_number;
ALTER TABLE customers ADD COLUMN IF NOT EXISTS verified_source VARCHAR(20) NULL AFTER verified_at;
INSERT IGNORE INTO role_permissions(role_key,perm,allowed) SELECT role_key,'admin.page_setup',allowed FROM role_permissions WHERE perm='admin.label_test';
INSERT IGNORE INTO user_permissions(user_id,perm,allowed) SELECT user_id,'admin.page_setup',allowed FROM user_permissions WHERE perm='admin.label_test';

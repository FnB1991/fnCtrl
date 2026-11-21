ALTER TABLE customers
 ADD COLUMN IF NOT EXISTS identity_key VARCHAR(255) NULL,
 ADD INDEX IF NOT EXISTS idx_customer_identity (identity_key);

CREATE TABLE IF NOT EXISTS customer_review_items (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 customer_id INT UNSIGNED NOT NULL,
 other_customer_id INT UNSIGNED NULL,
 item_type VARCHAR(40) NOT NULL,
 status ENUM('open','accepted','rejected','auto_closed') NOT NULL DEFAULT 'open',
 current_value MEDIUMTEXT NULL,
 suggested_value MEDIUMTEXT NULL,
 suggestion_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 resolved_at DATETIME NULL,
 resolved_by INT UNSIGNED NULL,
 UNIQUE KEY uq_customer_review_suggestion (customer_id,item_type,suggestion_hash),
 KEY idx_customer_review_status_type (status,item_type),
 CONSTRAINT fk_customer_review_customer FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE CASCADE,
 CONSTRAINT fk_customer_review_other FOREIGN KEY(other_customer_id) REFERENCES customers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO role_permissions(role_key,perm,allowed) SELECT role_key,'customers.review',1 FROM role_permissions WHERE perm='admin.settings' AND allowed=1;
INSERT IGNORE INTO role_permissions(role_key,perm,allowed) SELECT role_key,'customers.merge',1 FROM role_permissions WHERE perm='admin.settings' AND allowed=1;
INSERT IGNORE INTO user_permissions(user_id,perm,allowed) SELECT user_id,'customers.review',1 FROM user_permissions WHERE perm='admin.settings' AND allowed=1;
INSERT IGNORE INTO user_permissions(user_id,perm,allowed) SELECT user_id,'customers.merge',1 FROM user_permissions WHERE perm='admin.settings' AND allowed=1;

INSERT IGNORE INTO settings(setting_key,setting_value,description) VALUES
 ('customer_auto_normalize','1','Automatically normalize customer data'),
 ('customer_auto_reuse','1','Automatically reuse identical customers'),
 ('customer_bulk_verify','1','Enable bulk OpenStreetMap verification'),
 ('customer_reverify_days','365','Days before customer address reverification');

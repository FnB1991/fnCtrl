CREATE TABLE IF NOT EXISTS users (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, login VARCHAR(64) NOT NULL UNIQUE, display_name VARCHAR(120) NOT NULL,
 password_hash VARCHAR(255) NOT NULL, role VARCHAR(40) NOT NULL DEFAULT 'operator',
 active TINYINT(1) NOT NULL DEFAULT 1, must_change_pw TINYINT(1) NOT NULL DEFAULT 0,
 failed_logins INT UNSIGNED NOT NULL DEFAULT 0, locked_until DATETIME NULL, last_login_at DATETIME NULL,
 language CHAR(2) NOT NULL DEFAULT 'en', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, deleted_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS customers (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, company VARCHAR(190) NOT NULL, street VARCHAR(190) NOT NULL DEFAULT '',
 postcode_city VARCHAR(190) NOT NULL DEFAULT '', country VARCHAR(100) NOT NULL DEFAULT '', country_iso CHAR(2) NOT NULL DEFAULT '',
 active TINYINT(1) NOT NULL DEFAULT 1, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX idx_customer_company(company)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS carriers (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(150) NOT NULL UNIQUE, street VARCHAR(150) NOT NULL DEFAULT '', postcode_city VARCHAR(150) NOT NULL DEFAULT '', country VARCHAR(80) NOT NULL DEFAULT '', contact VARCHAR(150) NOT NULL DEFAULT '',
 phone VARCHAR(80) NOT NULL DEFAULT '', email VARCHAR(190) NOT NULL DEFAULT '', notes TEXT NULL, active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS shipments (
 sh VARCHAR(32) PRIMARY KEY, rev INT UNSIGNED NOT NULL DEFAULT 1,
 cmr_status ENUM('Printed','Cancelled') NOT NULL DEFAULT 'Printed',
 loading_status ENUM('Pending','Partial','Loaded') NOT NULL DEFAULT 'Pending',
 customer_id INT UNSIGNED NULL, company VARCHAR(190) NOT NULL, street VARCHAR(190) NOT NULL DEFAULT '',
 postcode_city VARCHAR(190) NOT NULL DEFAULT '', country VARCHAR(100) NOT NULL DEFAULT '', country_iso CHAR(2) NOT NULL DEFAULT '',
 is_amazon TINYINT(1) NOT NULL DEFAULT 0, pallets TINYINT UNSIGNED NOT NULL, ctn INT UNSIGNED NOT NULL,
 gross_kg DECIMAL(10,2) NOT NULL, net_kg DECIMAL(10,2) NOT NULL DEFAULT 0, net_kg_manual DECIMAL(10,2) NULL,
 sh_mode ENUM('auto','manual') NOT NULL DEFAULT 'auto', manual_reason VARCHAR(200) NULL,
 seal_no VARCHAR(40) NULL, load_photo VARCHAR(200) NULL,
 goods VARCHAR(200) NOT NULL DEFAULT 'Computer parts', instructions VARCHAR(500) NOT NULL DEFAULT '',
 planned_carrier VARCHAR(150) NOT NULL DEFAULT '', cmr_date DATE NOT NULL,
 printed_at DATETIME NOT NULL, printed_by VARCHAR(64) NOT NULL, last_change_at DATETIME NULL, last_change_by VARCHAR(64) NULL,
 loaded_at DATETIME NULL, loaded_by VARCHAR(64) NULL, loaded_carrier VARCHAR(150) NULL, truck_plate VARCHAR(40) NULL,
 load_notes VARCHAR(500) NULL, loading_event_id CHAR(36) NULL,
 cancelled_at DATETIME NULL, cancelled_by VARCHAR(64) NULL, cancel_reason VARCHAR(500) NULL,
 CONSTRAINT fk_ship_customer FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL,
 INDEX idx_ship_printed(printed_at), INDEX idx_ship_status(cmr_status,loading_status), INDEX idx_ship_company(company)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS shipment_refs (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sh VARCHAR(32) NOT NULL, position TINYINT UNSIGNED NOT NULL,
 crn VARCHAR(60) NOT NULL, crn_display VARCHAR(80) NOT NULL DEFAULT '', po VARCHAR(60) NOT NULL DEFAULT '', active TINYINT(1) NOT NULL DEFAULT 1,
 ref_type ENUM('crn','other') NOT NULL DEFAULT 'crn', ref_value VARCHAR(40) NOT NULL,
 crn_unique VARCHAR(40) GENERATED ALWAYS AS (IF(ref_type='crn',ref_value,NULL)) STORED,
 UNIQUE KEY uq_crn_new(crn_unique), UNIQUE KEY uq_sh_position(sh,position), KEY idx_sh_active_pos(sh,active,position),
 CONSTRAINT fk_ref_ship FOREIGN KEY(sh) REFERENCES shipments(sh) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS history (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, event_id CHAR(36) NOT NULL UNIQUE, ts DATETIME NOT NULL,
 user_login VARCHAR(64) NOT NULL, sh VARCHAR(32) NULL, event_type VARCHAR(80) NOT NULL,
 previous_value MEDIUMTEXT NULL, new_value MEDIUMTEXT NULL, revision INT UNSIGNED NULL,
 source VARCHAR(40) NOT NULL DEFAULT 'web', details MEDIUMTEXT NULL, ip_address VARCHAR(45) NULL,
 INDEX idx_hist_sh(sh), INDEX idx_hist_ts(ts), INDEX idx_hist_user(user_login), INDEX idx_hist_type(event_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS settings (
 setting_key VARCHAR(80) PRIMARY KEY, setting_value VARCHAR(1000) NOT NULL, description VARCHAR(255) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS pallets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sh VARCHAR(32) NOT NULL, pallet_no SMALLINT UNSIGNED NOT NULL,
 code VARCHAR(30) NOT NULL UNIQUE, status ENUM('active','void') NOT NULL DEFAULT 'active', scanned_at DATETIME NULL,
 scanned_by VARCHAR(64) NULL, scan_seq INT NULL, scan_source ENUM('camera','keyboard','manual') NULL,
 UNIQUE KEY uq_pallet_sh_no(sh,pallet_no), CONSTRAINT fk_pallet_sh FOREIGN KEY(sh) REFERENCES shipments(sh) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS scan_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, client_event_id CHAR(36) NOT NULL UNIQUE, ts DATETIME NOT NULL,
 user_login VARCHAR(64) NOT NULL, device_id VARCHAR(100) NULL, raw_code VARCHAR(120) NOT NULL, result VARCHAR(40) NOT NULL,
 sh_expected VARCHAR(32) NULL, sh_found VARCHAR(32) NULL, pallet_code VARCHAR(30) NULL,
 INDEX idx_scan_ts(ts), INDEX idx_scan_pallet(pallet_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS sh_counters (period CHAR(4) PRIMARY KEY, last_no INT UNSIGNED NOT NULL DEFAULT 0)
 ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS cmr_fields (
 field_key VARCHAR(80) PRIMARY KEY, x_mm DECIMAL(7,2) NOT NULL, y_mm DECIMAL(7,2) NOT NULL,
 w_mm DECIMAL(7,2) NOT NULL DEFAULT 0, h_mm DECIMAL(7,2) NOT NULL DEFAULT 0,
 font VARCHAR(40) NOT NULL DEFAULT 'Helvetica', size_pt DECIMAL(5,2) NOT NULL DEFAULT 9,
 align VARCHAR(10) NOT NULL DEFAULT 'left', visible TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS label_templates (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, is_default TINYINT(1) NOT NULL DEFAULT 0,
 width_mm DECIMAL(6,2) NOT NULL DEFAULT 152, height_mm DECIMAL(6,2) NOT NULL DEFAULT 102, elements JSON NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS schema_migrations (
 version VARCHAR(120) PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, checksum CHAR(64) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TRIGGER history_no_update BEFORE UPDATE ON history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='history is append-only';
CREATE TRIGGER history_no_delete BEFORE DELETE ON history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='history is append-only';

CREATE TABLE IF NOT EXISTS user_permissions (
 user_id INT UNSIGNED NOT NULL, perm VARCHAR(40) NOT NULL, allowed TINYINT(1) NOT NULL, PRIMARY KEY(user_id,perm), CONSTRAINT fk_user_permissions_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, ip VARCHAR(45) NOT NULL, login VARCHAR(64) NOT NULL, success TINYINT(1) NOT NULL DEFAULT 0, created_at DATETIME NOT NULL, INDEX idx_login_attempts_ip_created(ip,created_at), INDEX idx_login_attempts_login_created(login,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS roles (
 `key` VARCHAR(40) NOT NULL PRIMARY KEY,
 name_en VARCHAR(80) NOT NULL,
 name_pt VARCHAR(80) NOT NULL,
 name_nl VARCHAR(80) NOT NULL,
 is_system TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS role_permissions (
 role_key VARCHAR(40) NOT NULL,
 perm VARCHAR(40) NOT NULL,
 allowed TINYINT(1) NOT NULL DEFAULT 0,
 PRIMARY KEY(role_key,perm),
 CONSTRAINT fk_role_permissions_role FOREIGN KEY(role_key) REFERENCES roles(`key`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO roles(`key`,name_en,name_pt,name_nl,is_system) VALUES
 ('admin','Admin','Administrador','Beheerder',1),
 ('operator','Operator','Operador','Operator',1),
 ('viewer','Viewer','Visualizador','Kijker',1);
INSERT IGNORE INTO role_permissions(role_key,perm,allowed) VALUES
 ('admin','dashboard.view',1),('admin','shipments.view',1),('admin','shipments.create',1),('admin','shipments.print',1),('admin','shipments.correct',1),('admin','shipments.cancel',1),('admin','loading.view',1),('admin','loading.confirm',1),('admin','customers.view',1),('admin','customers.edit',1),('admin','carriers.view',1),('admin','carriers.edit',1),('admin','history.view',1),('admin','admin.users',1),('admin','admin.settings',1),('admin','admin.updates',1),('admin','admin.database',1),('admin','admin.integrity',1),('admin','admin.label_test',1),
 ('operator','dashboard.view',1),('operator','shipments.view',1),('operator','shipments.create',1),('operator','shipments.print',1),('operator','shipments.correct',1),('operator','shipments.cancel',1),('operator','loading.view',1),('operator','loading.confirm',1),('operator','customers.view',1),('operator','customers.edit',1),('operator','carriers.view',1),('operator','carriers.edit',1),('operator','history.view',1),('operator','admin.users',0),('operator','admin.settings',0),('operator','admin.updates',0),('operator','admin.database',0),('operator','admin.integrity',0),('operator','admin.label_test',0),
 ('viewer','dashboard.view',1),('viewer','shipments.view',0),('viewer','shipments.create',0),('viewer','shipments.print',0),('viewer','shipments.correct',0),('viewer','shipments.cancel',0),('viewer','loading.view',0),('viewer','loading.confirm',0),('viewer','customers.view',0),('viewer','customers.edit',0),('viewer','carriers.view',0),('viewer','carriers.edit',0),('viewer','history.view',0),('viewer','admin.users',0),('viewer','admin.settings',0),('viewer','admin.updates',0),('viewer','admin.database',0),('viewer','admin.integrity',0),('viewer','admin.label_test',0);

CREATE TABLE IF NOT EXISTS user_sessions (
 session_hash CHAR(64) NOT NULL PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 session_version BIGINT UNSIGNED NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_user_sessions_user(user_id),
 CONSTRAINT fk_user_sessions_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO settings(setting_key,setting_value,description) VALUES
 ('maintenance_mode','0','Manual maintenance mode enabled'),
 ('maintenance_message','','Optional message shown during manual maintenance'),
 ('maintenance_session_version','1','Global session revocation counter');


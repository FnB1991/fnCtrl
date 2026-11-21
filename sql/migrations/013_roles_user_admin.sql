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
SET @role_type = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='role' LIMIT 1);
SET @role_sql = IF(@role_type LIKE 'enum(%', 'ALTER TABLE users MODIFY role VARCHAR(40) NOT NULL DEFAULT ''operator''', 'SET @role_noop=1');
PREPARE role_stmt FROM @role_sql;
EXECUTE role_stmt;
DEALLOCATE PREPARE role_stmt;
SET @deleted_col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='deleted_at');
SET @deleted_sql = IF(@deleted_col=0, 'ALTER TABLE users ADD COLUMN deleted_at DATETIME NULL AFTER created_at', 'SET @role_noop=1');
PREPARE deleted_stmt FROM @deleted_sql;
EXECUTE deleted_stmt;
DEALLOCATE PREPARE deleted_stmt;

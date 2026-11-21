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

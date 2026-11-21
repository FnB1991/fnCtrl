CREATE TABLE IF NOT EXISTS user_permissions (
 user_id INT UNSIGNED NOT NULL,
 perm VARCHAR(40) NOT NULL,
 allowed TINYINT(1) NOT NULL,
 PRIMARY KEY(user_id,perm),
 CONSTRAINT fk_user_permissions_user FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

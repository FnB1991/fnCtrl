CREATE TABLE IF NOT EXISTS login_attempts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 ip VARCHAR(45) NOT NULL,
 login VARCHAR(64) NOT NULL,
 success TINYINT(1) NOT NULL DEFAULT 0,
 created_at DATETIME NOT NULL,
 INDEX idx_login_attempts_ip_created (ip, created_at),
 INDEX idx_login_attempts_login_created (login, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

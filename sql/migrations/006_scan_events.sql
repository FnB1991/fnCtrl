CREATE TABLE IF NOT EXISTS scan_events (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 client_event_id CHAR(36) NOT NULL UNIQUE,
 ts DATETIME NOT NULL,
 user_login VARCHAR(64) NOT NULL,
 device_id VARCHAR(100) NULL,
 raw_code VARCHAR(120) NOT NULL,
 result VARCHAR(40) NOT NULL,
 sh_expected VARCHAR(32) NULL,
 sh_found VARCHAR(32) NULL,
 pallet_code VARCHAR(30) NULL,
 INDEX idx_scan_ts(ts), INDEX idx_scan_pallet(pallet_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

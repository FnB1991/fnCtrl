CREATE TABLE IF NOT EXISTS pallets (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sh VARCHAR(32) NOT NULL,
 pallet_no SMALLINT UNSIGNED NOT NULL,
 code VARCHAR(30) NOT NULL UNIQUE,
 status ENUM('active','void') NOT NULL DEFAULT 'active',
 scanned_at DATETIME NULL,
 scanned_by VARCHAR(64) NULL,
 scan_seq INT NULL,
 scan_source ENUM('camera','keyboard','manual') NULL,
 UNIQUE KEY uq_pallet_sh_no (sh,pallet_no),
 CONSTRAINT fk_pallet_sh FOREIGN KEY (sh) REFERENCES shipments(sh) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

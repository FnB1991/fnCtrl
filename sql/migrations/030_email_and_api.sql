-- v2.8.0: outgoing e-mail (password reset, user invitations, CMR by e-mail) and the integration API.
--
-- E-mail addresses for users (password reset, invitations) and customers (CMR by e-mail). Carriers already have one.
ALTER TABLE users ADD COLUMN IF NOT EXISTS email VARCHAR(190) NOT NULL DEFAULT '';
ALTER TABLE customers ADD COLUMN IF NOT EXISTS email VARCHAR(190) NOT NULL DEFAULT '';
--
-- One-time links: password reset (30 minutes) and invitation to set a first password (72 hours). Only the SHA-256 of
-- the token is stored; the token itself is only in the e-mail.
CREATE TABLE IF NOT EXISTS password_links (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id INT UNSIGNED NOT NULL,
 purpose ENUM('reset','invite') NOT NULL,
 token_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NOT NULL,
 used_at DATETIME NULL,
 requested_ip VARCHAR(45) NOT NULL DEFAULT '',
 UNIQUE KEY uq_password_links_token(token_hash),
 KEY idx_password_links_user(user_id, purpose)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- API tokens. Only the SHA-256 of the token is stored; the first characters are kept to recognise it in the list.
CREATE TABLE IF NOT EXISTS api_tokens (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(80) NOT NULL,
 token_prefix VARCHAR(20) NOT NULL,
 token_hash CHAR(64) NOT NULL,
 scopes VARCHAR(200) NOT NULL DEFAULT '',
 created_by VARCHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 expires_at DATETIME NULL,
 last_used_at DATETIME NULL,
 last_used_ip VARCHAR(45) NULL,
 revoked_at DATETIME NULL,
 revoked_by VARCHAR(64) NULL,
 UNIQUE KEY uq_api_tokens_hash(token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- Requests per token and minute (rate limit); rows older than one day are removed by the housekeeping task.
CREATE TABLE IF NOT EXISTS api_requests (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 token_id INT UNSIGNED NOT NULL,
 requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_api_requests_token(token_id, requested_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- Shipments received through the API. They wait here ("Incoming orders") until an operator checks them and prints the
-- CMR, which creates the normal shipment (sh). The same Idempotency-Key from the same token returns the same order.
CREATE TABLE IF NOT EXISTS api_inbound (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 token_id INT UNSIGNED NOT NULL,
 idem_key VARCHAR(100) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 external_ref VARCHAR(100) NOT NULL DEFAULT '',
 payload MEDIUMTEXT NOT NULL,
 status ENUM('awaiting_print','printed','rejected','cancelled') NOT NULL DEFAULT 'awaiting_print',
 sh VARCHAR(32) NULL,
 status_reason VARCHAR(500) NOT NULL DEFAULT '',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_api_inbound_idem(token_id, idem_key),
 KEY idx_api_inbound_status(status, created_at),
 KEY idx_api_inbound_sh(sh),
 KEY idx_api_inbound_updated(updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- Status updates sent to the customer's system (webhook). Failed deliveries are retried by the housekeeping task.
CREATE TABLE IF NOT EXISTS webhook_deliveries (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 event VARCHAR(40) NOT NULL,
 sh VARCHAR(32) NULL,
 payload TEXT NOT NULL,
 status ENUM('pending','delivered','failed') NOT NULL DEFAULT 'pending',
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 last_code SMALLINT UNSIGNED NULL,
 last_error VARCHAR(200) NOT NULL DEFAULT '',
 next_attempt_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 delivered_at DATETIME NULL,
 KEY idx_webhook_status(status, next_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- New permission shipments.email ("Email CMR", depends on shipments.print). Admin always has it; every other role
-- starts denied, the same way as 028, because it sends documents outside the company.
INSERT IGNORE INTO role_permissions(role_key,perm,allowed)
SELECT `key`, 'shipments.email', 0 FROM roles WHERE `key` <> 'admin';

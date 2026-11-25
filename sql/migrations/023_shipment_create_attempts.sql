-- 2026-11-25: idempotency store for new-shipment creation attempts (prevention fix for
-- double-submission: double-click, browser back/resend, or a network-error retry of the
-- main creation form must not be able to create two shipments for the same attempt).
-- Purely additive: a brand-new table, no change to any existing table. One row per
-- client-supplied creation token; the UNIQUE key on `token` is the atomic claim point
-- (an INSERT that hits the unique key is how a second request learns it is a duplicate).
-- Rollback: DROP TABLE shipment_create_attempts; -- safe, holds only short-lived bookkeeping
-- rows, nothing else depends on it (sh has ON DELETE SET NULL so this never blocks a
-- shipment's own lifecycle, cancellation or otherwise, in either direction).
CREATE TABLE IF NOT EXISTS shipment_create_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  token CHAR(32) NOT NULL,
  status ENUM('pending','done','failed') NOT NULL DEFAULT 'pending',
  sh VARCHAR(40) NULL,
  error_message VARCHAR(500) NULL,
  created_at DATETIME NOT NULL DEFAULT UTC_TIMESTAMP(),
  completed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_shipment_create_attempts_token (token),
  CONSTRAINT fk_shipment_create_attempts_sh FOREIGN KEY (sh) REFERENCES shipments(sh) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

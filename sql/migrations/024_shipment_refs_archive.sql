-- 024: archive of removed or replaced shipment references (CRN/PO model, stage 2).
-- A reference that an edit removes or replaces is copied here before shipment_refs is rewritten. It is archived, not
-- deleted. No UNIQUE key on purpose: an archived CRN or PO no longer belongs to a shipment, so it can be used again.
-- Uniqueness applies only to the active lines in shipment_refs.
-- Re-execution after a partial failure: CREATE TABLE IF NOT EXISTS, so running it again changes nothing.
CREATE TABLE IF NOT EXISTS shipment_refs_archive (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sh VARCHAR(32) NOT NULL,
  rev INT UNSIGNED NOT NULL,
  position TINYINT UNSIGNED NOT NULL,
  ref_type ENUM('crn','other','po') NOT NULL,
  crn VARCHAR(60) NULL,
  crn_display VARCHAR(80) NOT NULL DEFAULT '',
  ref_value VARCHAR(40) NOT NULL,
  po VARCHAR(60) NOT NULL DEFAULT '',
  archived_at DATETIME NOT NULL,
  archived_by VARCHAR(64) NOT NULL,
  archive_reason VARCHAR(500) NOT NULL,
  INDEX idx_refarch_sh(sh),
  CONSTRAINT fk_refarch_ship FOREIGN KEY(sh) REFERENCES shipments(sh) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

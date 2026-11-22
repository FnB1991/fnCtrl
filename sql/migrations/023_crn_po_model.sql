-- 023: CRN/PO reference model, stage 1 (integrity and uniqueness).
-- Plan: FNCTRL_PLANO_TECNICO_REFERENCIAS.md, sections 6.1, 8.3 (M1, M5, M7).
-- Re-execution after a partial failure: ADD COLUMN / ADD UNIQUE KEY use IF NOT EXISTS, MODIFY ENUM
-- and INSERT IGNORE are idempotent. No CHECK constraint here: ADD CONSTRAINT IF NOT EXISTS is not
-- confirmed on MariaDB 11.8, so the po / po_key / ref_type rules are enforced by the generated column,
-- the UNIQUE key and the application (app/core/shipments.php).
-- Gate M4: this file fails at the UNIQUE key if live duplicate PO values already exist. Resolve them
-- by hand before retrying; the statements above it are safe to run again.
-- ref_type 'po' = a PO that has no CRN on its own line (only when setting allow_po_without_crn = 1).
ALTER TABLE shipment_refs MODIFY ref_type ENUM('crn','other','po') NOT NULL DEFAULT 'crn';

-- crn is NULL only for a PO-only line (ref_type 'po'). No artificial CRN is written. Existing rows keep their CRN.
-- crn_unique is IF(ref_type = 'crn', ref_value, NULL), so a PO-only line never takes part in the CRN unique key.
ALTER TABLE shipment_refs MODIFY crn VARCHAR(60) NULL;

-- po_key is derived from po, so it cannot drift from the value the user typed (normalized: trimmed, upper case).
ALTER TABLE shipment_refs ADD COLUMN IF NOT EXISTS po_key VARCHAR(60)
  GENERATED ALWAYS AS (IF(po <> '', UPPER(TRIM(po)), NULL)) STORED;

-- One PO belongs to one shipment line (1:1 CRN to PO, and a PO-only line uses the same key).
-- NULL po_key (no PO) is not constrained by MariaDB UNIQUE keys.
ALTER TABLE shipment_refs ADD UNIQUE KEY IF NOT EXISTS uq_po_key (po_key);

-- Default off: existing behaviour (a PO without CRN is rejected) is kept until the admin enables it.
INSERT IGNORE INTO settings (setting_key, setting_value, description)
  VALUES ('allow_po_without_crn', '0', 'Allow a PO without CRN as its own reference line (0 = no, 1 = yes)');

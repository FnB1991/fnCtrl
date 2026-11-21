-- Preserve legacy CRN values and classify them using the SPEC NNR pattern.
ALTER TABLE shipment_refs
  ADD COLUMN IF NOT EXISTS ref_type ENUM('crn','other') NOT NULL DEFAULT 'crn',
  ADD COLUMN IF NOT EXISTS ref_value VARCHAR(40) NULL;
UPDATE shipment_refs
SET ref_value = CASE
  WHEN UPPER(REGEXP_REPLACE(TRIM(COALESCE(crn_display, crn)), '[[:space:]\\-_./]', '')) REGEXP '^[0-9]{4}NNR[0-9]+$'
  THEN UPPER(REGEXP_REPLACE(TRIM(COALESCE(crn_display, crn)), '[[:space:]\\-_./]', ''))
  ELSE LEFT(TRIM(COALESCE(crn_display, crn)),40) END,
    ref_type = CASE
  WHEN UPPER(REGEXP_REPLACE(TRIM(COALESCE(crn_display, crn)), '[[:space:]\\-_./]', '')) REGEXP '^[0-9]{4}NNR[0-9]+$'
  THEN 'crn' ELSE 'other' END
WHERE ref_value IS NULL;
ALTER TABLE shipment_refs MODIFY ref_value VARCHAR(40) NOT NULL;
ALTER TABLE shipment_refs ADD COLUMN IF NOT EXISTS crn_unique VARCHAR(40)
  AS (IF(ref_type='crn', ref_value, NULL)) STORED;
-- Inactive references are historical snapshots already preserved by the pre-migration backup. Remove them before enforcing permanent unique keys.
DELETE FROM shipment_refs WHERE active=0;
-- Legacy unique key on crn is intentionally retained until data validation confirms safe removal.
-- uq_crn_new enforces permanent uniqueness of normalized CRNs.
ALTER TABLE shipment_refs ADD UNIQUE KEY IF NOT EXISTS uq_crn_new (crn_unique);
ALTER TABLE shipment_refs ADD UNIQUE KEY IF NOT EXISTS uq_sh_position (sh, position);

-- Remove the legacy CRN uniqueness constraint. uq_crn_new(crn_unique) is the canonical uniqueness rule.
ALTER TABLE shipment_refs DROP INDEX IF EXISTS uq_crn;

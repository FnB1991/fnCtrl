ALTER TABLE shipments ADD COLUMN IF NOT EXISTS loaded_source VARCHAR(20) NULL AFTER load_notes;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS loaded_recorded_at DATETIME NULL AFTER loaded_at;

-- Preserve historical net_kg values; do not copy the old calculated value.
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS net_kg_manual DECIMAL(10,2) NULL;

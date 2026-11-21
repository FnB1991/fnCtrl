-- Idempotent: shipment manual SH metadata.
ALTER TABLE shipments
  ADD COLUMN IF NOT EXISTS sh_mode ENUM('auto','manual') NOT NULL DEFAULT 'auto',
  ADD COLUMN IF NOT EXISTS manual_reason VARCHAR(200) NULL,
  ADD COLUMN IF NOT EXISTS seal_no VARCHAR(40) NULL,
  ADD COLUMN IF NOT EXISTS load_photo VARCHAR(200) NULL;

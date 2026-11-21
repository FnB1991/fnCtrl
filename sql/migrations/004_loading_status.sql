-- Expand loading state without changing existing Pending/Loaded rows.
ALTER TABLE shipments MODIFY loading_status ENUM('Pending','Partial','Loaded') NOT NULL DEFAULT 'Pending';

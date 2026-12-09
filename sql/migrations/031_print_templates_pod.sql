-- v2.9.0: shipment templates, seal number and loading photos, proof of delivery.
--
-- Shipment templates: the consignee, cargo and planned carrier of a shipment kept under a name, to start a new CMR.
CREATE TABLE IF NOT EXISTS shipment_templates (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(80) NOT NULL,
 payload TEXT NOT NULL,
 created_by VARCHAR(64) NOT NULL DEFAULT '',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_shipment_templates_name(name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- Seal number of the loaded truck or trailer (entered when the loading is confirmed) and the delivery outcome.
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS seal_number VARCHAR(40) NOT NULL DEFAULT '';
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS delivery_status ENUM('not_delivered','delivered','delivered_with_reservations','refused') NOT NULL DEFAULT 'not_delivered';
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS delivered_at DATETIME NULL;
--
-- Files of a shipment: loading photos, delivery photos taken by the receiver, and proof-of-delivery documents
-- uploaded by the office (a signed CMR copy, for example). The files are stored outside the web root.
CREATE TABLE IF NOT EXISTS shipment_files (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sh VARCHAR(32) NOT NULL,
 kind ENUM('loading','delivery','pod') NOT NULL,
 file_path VARCHAR(255) NOT NULL,
 mime VARCHAR(60) NOT NULL,
 bytes INT UNSIGNED NOT NULL DEFAULT 0,
 sha256 CHAR(64) NOT NULL,
 uploaded_by VARCHAR(64) NOT NULL DEFAULT '',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_shipment_files_sh(sh, kind),
 KEY idx_shipment_files_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- Proof of delivery: the receiver's confirmation on the public page (QR code on the CMR) or a record made by the
-- office. The latest record decides shipments.delivery_status. Kept 2 years (housekeeping task).
CREATE TABLE IF NOT EXISTS shipment_pod (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 sh VARCHAR(32) NOT NULL,
 outcome ENUM('delivered','delivered_with_reservations','refused') NOT NULL,
 receiver_name VARCHAR(120) NOT NULL DEFAULT '',
 remarks VARCHAR(1000) NOT NULL DEFAULT '',
 signature_path VARCHAR(255) NOT NULL DEFAULT '',
 source ENUM('receiver','office') NOT NULL,
 recorded_by VARCHAR(64) NOT NULL DEFAULT '',
 ip VARCHAR(45) NOT NULL DEFAULT '',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_shipment_pod_sh(sh),
 KEY idx_shipment_pod_created(created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
--
-- New permissions: shipments.templates (manage templates, depends on shipments.create) and shipments.pod (record a
-- delivery and upload proof of delivery, depends on shipments.view). Operators get both by default, Viewers neither,
-- the same as the other shipment permissions; no rows are needed for that default.

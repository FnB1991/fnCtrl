-- v1.3.0-pl6: carrier address for CMR box 16 (CMR Convention art. 6(1)(c): name AND address of the carrier)
ALTER TABLE carriers
 ADD COLUMN IF NOT EXISTS street VARCHAR(150) NOT NULL DEFAULT '' AFTER name,
 ADD COLUMN IF NOT EXISTS postcode_city VARCHAR(150) NOT NULL DEFAULT '' AFTER street,
 ADD COLUMN IF NOT EXISTS country VARCHAR(80) NOT NULL DEFAULT '' AFTER postcode_city;

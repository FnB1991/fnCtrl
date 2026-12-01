-- v2.2.0: optional planned transport details captured when the CMR is created or corrected, next to the
-- existing planned_carrier: planned pickup date, driver name, truck (tractor unit) plate and trailer plate.
-- These are planning data only. They are NOT printed on the CMR (the print layer is unchanged) and they do not
-- replace the actual values recorded at loading confirmation (loaded_carrier, truck_plate).
-- All columns are NULL-able with no default, so existing rows are untouched and the migration is purely additive.
-- `shipments` is a live table (the loading scanner writes to it): apply outside an active loading window as a precaution.
-- Rollback (see release/production/ROLLBACK.md, it deletes the planned details entered since the upgrade):
--   ALTER TABLE shipments DROP COLUMN planned_trailer_plate, DROP COLUMN planned_truck_plate,
--   DROP COLUMN planned_driver_name, DROP COLUMN planned_pickup_date
--   Leaving the columns in place is safe: 2.1.x code writes explicit column lists and ignores them when it reads a row.
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS planned_pickup_date DATE NULL AFTER planned_carrier;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS planned_driver_name VARCHAR(100) NULL AFTER planned_pickup_date;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS planned_truck_plate VARCHAR(40) NULL AFTER planned_driver_name;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS planned_trailer_plate VARCHAR(40) NULL AFTER planned_truck_plate;

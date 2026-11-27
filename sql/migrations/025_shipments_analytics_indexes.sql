-- v1.9.0 Fase 2 (FNCTRL Analytics): shipments already has idx_ship_printed(printed_at),
-- idx_ship_status(cmr_status,loading_status) and idx_ship_company(company), but nothing on customer_id,
-- loaded_at or loaded_carrier -- the three columns the new Analytics/Reports grouping and period-filter
-- queries (and the Dashboard's custom-period mode, Fase 3) lean on most heavily. Without these, grouping
-- by customer or carrier, or filtering by loaded_at, forces a full table scan once `shipments` is no
-- longer tiny.
-- customer_id and loaded_carrier are each added as their own single-column index (both are used mainly
-- as GROUP BY / equality-filter columns on their own, not usually together in the same WHERE clause, so a
-- composite index would not buy anything a single-column index doesn't already give). loaded_at is also
-- its own index since it is filtered as a range (BETWEEN/>=/<) independently of the grouping dimension.
-- `shipments` is a live table (the loading scanner writes to it continuously): ADD INDEX IF NOT EXISTS in
-- MariaDB uses the InnoDB online DDL path (ALGORITHM=INPLACE) for a plain secondary index, which does not
-- block concurrent reads and only briefly blocks concurrent writes at the very end of the operation --
-- it is not instantaneous or lock-free, and should still be applied outside an active loading window as a
-- precaution, not relied on to be invisible under load.
-- Rollback: DROP INDEX idx_ship_customer ON shipments; DROP INDEX idx_ship_loaded_at ON shipments;
--           DROP INDEX idx_ship_loaded_carrier ON shipments; -- safe, purely additive secondary indexes.
ALTER TABLE shipments
  ADD INDEX IF NOT EXISTS idx_ship_customer (customer_id),
  ADD INDEX IF NOT EXISTS idx_ship_loaded_at (loaded_at),
  ADD INDEX IF NOT EXISTS idx_ship_loaded_carrier (loaded_carrier);

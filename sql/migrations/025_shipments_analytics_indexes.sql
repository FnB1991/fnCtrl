-- v1.9.0 Fase 2 (FNCTRL Analytics): shipments already has idx_ship_printed(printed_at),
-- idx_ship_status(cmr_status,loading_status) and idx_ship_company(company). The new Analytics/Reports
-- grouping and period-filter queries (and the Dashboard's custom-period mode, Fase 3) also lean heavily
-- on customer_id, loaded_at and loaded_carrier.
-- customer_id is DELIBERATELY NOT added here: shipments already has
-- `CONSTRAINT fk_ship_customer FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL`
-- (sql/schema.sql), and InnoDB always requires -- and auto-creates when none is given -- an index on a
-- foreign key's referencing column. Adding ADD INDEX IF NOT EXISTS idx_ship_customer(customer_id) here
-- would not be caught by IF NOT EXISTS (that only matches by index NAME, not by indexed columns) and
-- would silently create a second, functionally redundant index on the same column. Checked with this
-- reasoning rather than a live EXPLAIN against production, since this environment has no MariaDB server;
-- confirm with `SHOW INDEX FROM shipments` in staging before applying, and skip this migration entirely
-- if that shows customer_id is not already indexed for any reason.
-- loaded_carrier is added as its own single-column index (used mainly as a GROUP BY / equality-filter
-- column on its own, not usually together with other columns in the same WHERE clause, so a composite
-- index would not buy anything a single-column index doesn't already give). loaded_at is also its own
-- index since it is filtered as a range (BETWEEN/>=/<) independently of the grouping dimension.
-- `shipments` is a live table (the loading scanner writes to it continuously): ADD INDEX IF NOT EXISTS in
-- MariaDB uses the InnoDB online DDL path (ALGORITHM=INPLACE) for a plain secondary index, which does not
-- block concurrent reads and only briefly blocks concurrent writes at the very end of the operation --
-- it is not instantaneous or lock-free, and should still be applied outside an active loading window as a
-- precaution, not relied on to be invisible under load.
-- Rollback: DROP INDEX idx_ship_loaded_at ON shipments; DROP INDEX idx_ship_loaded_carrier ON shipments;
--           -- safe, purely additive secondary indexes.
ALTER TABLE shipments
  ADD INDEX IF NOT EXISTS idx_ship_loaded_at (loaded_at),
  ADD INDEX IF NOT EXISTS idx_ship_loaded_carrier (loaded_carrier);

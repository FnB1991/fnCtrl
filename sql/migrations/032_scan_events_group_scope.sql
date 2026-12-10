-- v2.11.3: a combined loading session (several shipments scanned together, "Scan selected together") records its
-- comma-separated SH list in scan_events.sh_expected. The column was VARCHAR(32), the length of ONE SH, so a session
-- of three or more shipments failed every scan with error 1406 (data too long) in strict mode.
-- VARCHAR(1024) holds LOADING_GROUP_MAX_SHIPMENTS (30, app/core/loading_group.php) SH of up to 32 characters plus the
-- commas (30 x 32 + 29 = 989). Widening a VARCHAR keeps every existing value; the column has no index, so no index
-- length limit applies. Running it again is harmless (same definition).
ALTER TABLE scan_events MODIFY COLUMN sh_expected VARCHAR(1024) NULL;

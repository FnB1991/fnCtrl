# fnControl 1.2.7-pl8

Requires: `1.2.7-pl7`
Database migrations: none

## CSV import (blocking fixes)
- Restored legacy CSV imports without an ID column, including shared normalization and customer deduplication/reuse.
- A blank ID creates or reuses a customer; an unknown nonblank ID is reported as a row-level error and does not abort other rows.
- Preview reports updated, created, reused and error totals, with up to 200 row-level differences/errors.
- Normalized no-op rows are skipped: no UPDATE and no customer history entry. An unchanged export/re-import therefore produces zero updates.
- CSV formula-protection apostrophes are removed on import when they precede a formula-leading value, including values such as `-Foo` and `+31` (with intervening whitespace).
- Missing CSV columns preserve existing values, including customer active status.
- Import normalization compares the CSV input with its normalized value and records import-origin history (`source=import`), never an automatic/undoable event.
- Customer change audit entries produced by CSV import use `source=import`.

## Permissions, verification and review UI
- Bulk verification endpoint and batch helper now enforce `customer_bulk_verify`; the UI button is hidden when disabled.
- Merge preview and confirmation explicitly require `customers.merge`.
- Verification progress uses translated data attributes and accumulates totals across batches.
- Review type filter is a select; country ISO filter added.
- Pause handling updates `last_id` only after the pause check.
- Automatic customer undo recalculates `identity_key`.
- Merge target history records the number of shipments relinked.
- CLI `--dry-run` no longer writes a history event.

## Layout
- Desktop review/history action alignment uses explicit action classes.
- History table uses 12 columns when Actions is present and 11 when it is absent; the IP column aligns right in the latter case.

## Tests
- Added `tests/v127pl8_csv_and_permissions_test.php` covering the CSV and permission regression contracts.
- Updated existing static/render tests to reflect the revised CSV import and history table behavior.

# Changelog — fnControl v1.2.7-pl7

## Added
- Explicit bulk customer verification via CLI and Admin UI, with shared lock, throttling, pause handling and progress.
- Customer review queue with filters, individual and batch apply/reject actions.
- Manual customer merge with preview, transaction, shipment customer_id relinking and immutable shipment snapshots.
- Automatic-change history source and guarded undo that refuses stale/conflicting state.
- CSV export with customer ID and verification fields; CSV import by ID with mandatory preview and confirmation.

## Fixed
- `db_column_exists()` now uses only `information_schema.COLUMNS`; no SHOW fallback.
- Review table existence checks use `information_schema.TABLES`.
- Review suggestions use a stable hash that excludes volatile verification metadata, preventing rejected suggestions from reappearing.
- Duplicate suspects cannot be applied as address suggestions; they must use the merge workflow.
- New tables follow desktop list alignment and 100% column-width rules at 900px and above.

## Compatibility
- Version: `1.2.7-pl7`
- Requires: `1.2.7-pl6`
- Migration: none
- No CMR PDF or shipment snapshot rendering files changed.

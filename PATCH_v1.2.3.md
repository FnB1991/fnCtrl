# PATCH_v1.2.3 — fnControl 1.2.3

**Base:** fnControl 1.2.2 (approved production package)  
**Requires:** `1.2.2`  
**Version:** `1.2.3`  
**Migration:** `018_loading_fields.sql`  
**Package type:** incremental; contains only changed/new files and release metadata.

## Summary

Release 1.2.3 fixes the loading confirmation schema gap, records the operator-entered actual loading time separately from the system-recorded time, makes dashboard KPI cards open matching filtered shipment lists, removes the dashboard's inline click handler, and completes the CMR preview/position CSV alignment.

## 1. Migration 018 — loading columns

`sql/migrations/018_loading_fields.sql` contains only these idempotent SQL statements:

```sql
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS loaded_source VARCHAR(20) NULL AFTER load_notes;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS loaded_recorded_at DATETIME NULL AFTER loaded_at;
```

- `loaded_source` already exists in the current production database because it was added manually; `IF NOT EXISTS` makes the production migration a no-op for that column.
- `loaded_recorded_at` stores the UTC time when the loading action is recorded.
- No PHP post-migration routine was added. Migration data/schema work remains inside SQL migration files; no `SELECT` statement is used in a migration.

A new generic regression test, `tests/shipments_schema_columns_test.php`, extracts the `shipments` columns from `sql/schema.sql`, applies shipment `ADD COLUMN` declarations from all migrations, and verifies every explicit `INSERT`/`UPDATE shipments` column used by `app/core/shipments.php` exists in the resulting schema.

## 2. Actual loading date/time

- Added `Loaded at / Carregado em / Geladen op` as a required `datetime-local` field in the loading dialog and the shipment detail loading form.
- The initial value is current `Europe/Amsterdam` time. The loading dialog refreshes it when opened.
- The review step displays the selected date/time.
- `mark_loaded()` strictly parses the Amsterdam local value, converts it to UTC and stores it in `shipments.loaded_at`.
- `loaded_recorded_at` is written with `UTC_TIMESTAMP()`.
- Server-side validation rejects empty/invalid values, values more than five minutes in the future, values before `printed_at`, and values older than seven days. Error messages are translated in EN/PT/NL.
- The `Loaded` history event includes both UTC timestamps and the selected local time.
- Shipment detail, shipment list and shipment CSV show the actual `loaded_at` in Amsterdam local time.
- Dashboard/report calculations continue using `loaded_at`, which now represents the actual loading time.
- Reverting a loading clears both `loaded_at` and `loaded_recorded_at`.

## 3. Dashboard cards and shipment filters

Dashboard cards are links:
- Pending → Loading.
- Loaded today → Shipments with `loading_status=Loaded`, `cmr_status=Printed`, and `loaded_at` in today's `Europe/Amsterdam` interval.
- Created today → Shipments with `printed_at` in the same interval used by the dashboard's existing `$createdSql`.
- This month → Shipments with `printed_at` from the first day of the current month through the dashboard's existing exclusive tomorrow boundary.
- Partial loading → Shipments with `cmr_status=Printed` and `loading_status=Partial`.

The shipment filter uses `period=loaded_today|created_today|created_month|partial` for dashboard links and `date_field=loaded|created|cmr` with `from`/`to` for manual date ranges. Amsterdam local day boundaries are converted to UTC before querying `loaded_at` and `printed_at`. Active filters are labelled on screen and include a Clear filters link. CSV export uses the same query and therefore respects the active filter.

The default 90-day window is bypassed for explicit period/date filters so the destination list contains the same records counted by the dashboard card.

## 4. CSP-safe overdue badge

Removed the inline `onclick` from the overdue badge in `app/views/dashboard.php`. The badge now uses `data-scroll-target="dashboard-overdue-list"` and the delegated click behavior lives in the new external `public/assets/dashboard.js`, loaded with `asset_url()`.

`tests/csp_inline_handlers_test.php` statically checks the source of `app/views/*.php`, `public/*.php`, and `app/core/render.php` for inline event-handler attributes and `javascript:` URLs.

## 5. CMR preview and duplicate customer matching

- Removed `$cmrPositionOverrides` from `app/views/new.php`.
- The preview now reads the configured `cmr_position_file` with `parse_csv_rows()`, the same CSV source used by `cmr_pdf()`. The preview no longer reads `cmr_fields`.
- `tests/cmr_v122_regression_test.php` no longer reads the root `manifest.json`, which may be stale on an already-installed site. It checks the installed `VERSION` file instead.
- The "Save customer" duplicate lookup compares both the submitted and `normalize_address_commas()` versions of `street` and `postcode_city`. The shipment `customer_snapshot` remains unchanged.

## 7. CMR box 21 — `e_city`

Only the `e_city` row in `app/data/cmr_field_positions_mm.csv` was changed:

| Property | 1.2.2 | 1.2.3 |
|---|---:|---:|
| x | 45.0 mm | **46.0 mm** |
| y | 245.5 mm | 245.5 mm |
| width | 14.0 mm | **13.8 mm** |
| font | Arial 9pt, left aligned | **Arial 8pt, left aligned** |

`e_date` is unchanged. `cmr_scale_y` is unchanged at `1.000`. Because the PDF and preview now use the same configured CSV, the adjustment is reflected automatically in both.

## Testado aqui

- PHP lint: all changed PHP files passed.
- Node syntax: `app.js`, `dashboard.js`, and `shipment-form.js` passed `node --check`.
- PHP suite: **44/44 tests passed**, including version sequence `1.2.3`, the new shipment schema-column test, loading/dashboard/CMR regression tests, and the static CSP source test.
- View rendering: **7/7** deterministic view renders passed, including Dashboard and Loading.
- Chromium smoke test: Dashboard KPI navigation, overdue scroll action, loading datetime/review, and CSV-driven CMR preview were exercised. Responsive checks passed at 390, 768, and 1280 px; no browser console errors or CSP violation events were observed.
- `manifest_zip_test.py`: package-level ZIP/manifest/hash correspondence is checked against the final archive separately.

## Pendente em produção

1. Take a database backup and install the incremental ZIP through the normal updater. The updater must run migration 018; `loaded_source` should be left unchanged where it already exists, while `loaded_recorded_at` is added.
2. Confirm a loading action with an actual local time, then verify `loaded_at`, `loaded_recorded_at`, History, and the clear behavior when loading is reverted.
3. Compare each dashboard card count with its destination list in production, including around Amsterdam midnight.
4. Print an AVC-2002 CMR and verify `Eindhoven` no longer approaches the pre-printed `le / de` text. Confirm box 21 and the preview.
5. Verify the production updater and MariaDB 11.8 migration execution; this environment did not connect to the production database.

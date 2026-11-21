# Patch notes — fnControl 1.2.7-pl8

**Release:** `1.2.7-pl8`  
**Requires:** `1.2.7-pl7`  
**Migrations:** none  
**Deployment:** incremental patch; preserve production `config.php`, `storage/`, and installation files.

## Files changed
- `app/core/customer_quality.php`
- `app/core/helpers.php`
- `app/views/customer-review.php`
- `app/views/customers.php`
- `app/views/history.php`
- `bin/fncontrol-verify-customers.php`
- `lang/en.php`, `lang/pt.php`, `lang/nl.php`
- `public/assets/app.css`
- `public/assets/customer-review.js`
- `public/index.php`
- regression tests under `tests/`
- `VERSION`, this patch note and changelog

## Important behavior
CSV import now supports both legacy files without IDs and ID-based updates. Empty IDs create/reuse; unknown IDs are row-level errors. The preview includes row counts and field-level differences. Rows with no normalized changes are skipped without UPDATE or history. Import-origin changes are recorded with `source=import`; import normalization is not undoable as an automatic event. Missing columns do not overwrite values.

Bulk verification is disabled unless the `customer_bulk_verify` setting is enabled. Customer merge preview/confirmation require `customers.merge`. CLI dry-run does not write history.

## Validation limits
PHP lint and the repository PHP test scripts are run for this patch. No live MariaDB integration, live OSM request, or browser visual test is implied by static tests. Validate the CSV round-trip and merge flows in homologation before production deployment.

# fnControl 1.1.0-alpha6

- **Requires:** 1.1.0-alpha5
- **Version:** 1.1.0-alpha6
- **Patch type:** incremental
- **Database migrations:** none

## Included

### Translation regressions
- Restored `pallets`, `gross_kg` and `net_kg` in EN/PT/NL with the requested translations.
- Added `err_invalid_action` in EN/PT/NL.
- Added the missing `file` label after the new translation coverage test identified the existing literal `t('file')` call in the Integrity page.
- Added `tests/lang_keys_test.php`. It scans literal `t('key')` and `t("key")` calls in `app/` and `public/`, fails when any referenced key is absent from any language, and fails when EN/PT/NL do not have identical key sets. This test is included in this and future patches.

### Small UI corrections
- Customers table column heading now uses **Status** in EN/PT/NL, consistent with the customer form.
- New Shipment label preview now uses the English-only placeholder **Customer name**, both before and after the live preview update.

No schema changes, migrations, permission changes or CSRF-flow changes are required.

## Testado aqui

- Production baseline: reconstructed alpha5 tree from the supplied alpha4 production source plus the alpha5 incremental patch; `VERSION` was `1.1.0-alpha5` and all 141 entries in its `CHECKSUMS.sha256` passed.
- Restored translation values verified exactly in EN/PT/NL.
- EN/PT/NL each expose 635 unique keys and their key sets are identical.
- `tests/lang_keys_test.php`: passed; all 417 literal translation keys referenced in `app/` and `public/` exist in all three languages.
- `tests/alpha6_static_test.php`: 21/21 checks passed.
- PHP syntax: all PHP files passed `php -l`.
- Regression suite: alpha2 (12), alpha3 (26), alpha4 (46), alpha5 (35), alpha6 (21), client IP (8), dashboard translations, login throttle and version sequence tests passed.
- Patch ZIP: every member except `manifest.json` is declared in `manifest.files` with its SHA-256; no prohibited `config.php`, `storage/` or `install.lock` files.
- Incremental simulation: alpha6 applied over the alpha5 tree; resulting complete-tree checksums all passed.

## Pendente em produção

1. Install through the fnControl updater over **1.1.0-alpha5**; confirm backup, successful update and Integrity version `1.1.0-alpha6`.
2. Open Create Shipment and Detail in EN/PT/NL; confirm the Pallets, Gross weight (kg) and Net weight (kg) labels are translated correctly.
3. Open Integrity and confirm the File column heading is translated.
4. Open Customers and confirm the table heading reads Status in EN/PT/NL.
5. Open Create Shipment with an empty customer field and confirm the label preview displays **Customer name** in English; enter a customer and confirm the preview replaces it.
6. Run `php tests/lang_keys_test.php` on the installed version and confirm it passes.

**Do not install over a version other than 1.1.0-alpha5.** The patch requires 1.1.0-alpha5.

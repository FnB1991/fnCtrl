# Changelog

## 1.2.6-pl4
- Prevent shipment action menus from flashing at the origin during portal open/close by keeping the panel hidden until its final position is calculated.
- Add customer table row anchors so verification and editing return to the same filtered page and highlight the affected customer.
- Treat a valid empty OpenStreetMap response as a normal no-result outcome, not a technical failure; only transport/HTTP/JSON errors are logged.
- Align mobile More menu entries to the left with consistent 48 px rows, icons, separators and a three-button EN/PT/NL segmented language control.
- Move the optional customer VAT field into the New CMR Recipient section, simplify the Responsible section and preserve VAT when a CMR correction does not submit that field.
- Prevent an expired-session URL language parameter from overriding the user's saved language after login.
- No database migration. CMR PDF generation and shipment snapshots remain unchanged.

## 1.2.6-pl3
- Improve WCAG 2.1 AA contrast for sidebar navigation, focus indicators and form-control borders; add translated skip-to-content links.
- Fix shipment action-menu stacking; add 400 ms fine-pointer hover close, first-item focus and arrow-key navigation.
- Preserve typed house numbers when OSM returns a street without a house number; record street-level verification as `osm-street`.
- Automatically create and link a customer for a new recipient in the CMR transaction; verify new customer addresses before shipment creation when online verification is enabled.
- On correction, link an existing matching customer, update the shipment's own automatically created customer only when no other shipments use it, or create a new customer otherwise.
- No database migration. CMR PDF generation and shipment snapshot fields remain unchanged.

## 1.2.6-pl2
- Fix GET filters on Customers, Carriers, Shipments and History so searches remain on the selected list and reset pagination to page 1.
- Add permission-aware global search across shipments, customers and carriers, with grouped counts, filtered list links and direct navigation for exact SH matches.
- Ensure only one shipment action menu is open at a time; outside click and Escape close it, with focus restored to the trigger.
- Standardize CRN examples and validation text on the official separator-free `AAMMNNRnnnnnn` format.
- Preserve customer/carrier filters and pagination across edits, verification, imports and status changes; highlight the affected row.
- Move update apply/rollback confirmations into accessible dialogs requiring the admin password and acknowledgement.
- Introduce the fnCtrl visual identity, Navy/Teal/Cloud theme, logos, favicons and installable web manifest.
- No database migration. CMR PDF generation and shipment snapshots are unchanged.

## 1.2.6-pl1
- Preserve the existing customer address convention when comparing OpenStreetMap suggestions: English country names are derived from fnControl’s existing ISO mapping, postcode/city is formatted as `postcode - city`, and house-number suffix casing is retained when the values are equivalent.
- Normalize address comparisons (case, accents, repeated spaces, hyphens and commas) so equivalent OSM results verify directly without opening a review.
- Show review differences field by field, highlight only changed suggestions, and clear the review state after a choice, cancel, or navigation.
- Remove fixed action-button widths and keep customer/carrier actions readable in EN/PT/NL. Add a Chromium regression that checks `scrollWidth <= clientWidth` at 1280 px.
- Resolve What’s new dates exclusively from successful entries in the updater history; missing dates remain “Data not recorded”. Correct the 1.2.0 notes and add the requested 1.2.4 correction and 1.2.6 footer-improvement entries.
- Compact the Label logo removal control and align the CMR X-scale label with the Y-scale convention.
- No database migration. CMR PDF generation and shipment snapshots are unchanged.

## 1.2.6
- Add a dedicated Page setup page with CMR calibration/positioning and label configuration tabs; redirect the legacy Label test route to the Label tab and migrate existing `admin.label_test` grants to `admin.page_setup`.
- Simplify the Database page with a clean Updated state, collapsed technical details, pending-migration confirmation dialog and server-side acknowledgement validation.
- Improve Updates history with translated status pills, Amsterdam-local timestamps, friendly backup/migration descriptions, and grouped started/final events.
- Add optional customer VAT and online address/VAT verification through Nominatim and VIES, with user-controlled suggestions, a shared one-request-per-second Nominatim throttle, non-blocking service failures, and optional VAT CSV support.
- Add a localized What’s new page and version footer on logged-in pages and login; summarize user-facing release notes from 1.0.x onward.
- Improve Customers/Carriers actions, move the CMR Responsible selector to section 04, show user display names in shipment details, and localize displayed weights; CMR PDF generation and existing shipment customer snapshots remain unchanged.
- Add migration 020 with idempotent customer VAT/verification columns and permission-copy inserts. No production migration was executed during local validation.


## 1.2.4-pl2
- Fix the mobile Loading carrier row: carrier name and Load button wrap onto separate full-width lines, keeping “A definir” and long carrier names visible at 390 px.
- Keep desktop Loading carrier name and Load button on one line; long names truncate with ellipsis while retaining the full carrier name in the title attribute.
- Wrap every Loading table cell's content in one direct child, including Customer and its country ISO, so mobile grid labels cannot split sibling nodes into separate columns.
- Add Chromium coverage with real Loading fixture rows for an undefined carrier, a long carrier name, GB customer alignment, minimum cell widths, no horizontal overflow, and desktop truncation.
- No database migration is required.

## 1.2.4
- Fix checkbox/radio sizing and alignment, button text centering, dashboard KPI spacing, shipment filters, reference rows, loading carrier layout, and User Administration action widths.
- Rework the Shipments action column so only Correct and the ⋯ menu remain in the row; Reprint, History, and Cancel are available inside a viewport-positioned menu that is not clipped by the table container.
- Set shipment table widths to 12/22/18/11/9/12/16 percent (100% total), preserve reference wrapping, and remove conflicting desktop min-width rules.
- Add 50-row pagination to Shipments while preserving q, status, period, date_field, from, and to filters. CSV export remains unpaginated; dashboard counts remain independent of list pagination.
- Accept loading in the same minute as printing by comparing against printed_at rounded down to the minute.
- Restore the readable SVG sanitization regex and explicitly allowlist that source expression in the CSP scanner with dedicated sanitizer tests.
- No database migration is required.

## 1.2.2
- Move gross weight out of the CMR summary; retain it only in box 11.
- Move the goods description into the summary row and render singular/plural Pallet labels.
- Correct box 21 and box 23 print positions; keep the existing production calibration unchanged.
- Normalize address commas when a customer is saved directly from the shipment form, without changing the shipment snapshot.
- Record the migration-runner rule: future data corrections must be in SQL within the migration or documented as a manual command; never use SELECT with PDO::exec; use DO 1; for a no-op migration.
- No migration is included in 1.2.2.

## 1.2.1
- Normalize comma spacing in customer street and postcode/city fields on save and CSV import; the 23-record production backfill was run manually after installation because the updater had already loaded the previous migrations.php.
- Use PDO::exec()-compatible `DO 1;` in migration 016 and add Admin-only-by-default CSV export permissions for customers, carriers, and shipments (migration 017).
- Add EN/PT/NL permission labels and regression tests for address normalization and export permissions.

# fnControl 1.2.0-pl2

- References (CRN/other) and PO are now always stored and printed in UPPERCASE, even if typed in lowercase; the form converts them while typing.

# fnControl 1.2.0-pl1

- Fixed creating/correcting a shipment whose recipient does not match an existing customer (and "save customer" not ticked): `customer_id` was bound as an empty string and MariaDB (strict mode) rejected it with SQLSTATE 22007 / 1366. It is now stored as NULL.

# fnControl 1.2.0

- First production release. Consolidates 1.1.2-pl2 without code changes. See RELEASE_NOTES_v1.2.0.md.

# fnControl 1.1.2-pl2

- Fixed Integrity view: baseline lines under `bin/` were skipped when reading `CHECKSUMS.sha256`, so `bin/fncontrol-2fa-reset.php` was always reported as Extra.

# fnControl 1.1.2-pl1

- Fixed User Administration table: the Actions column (Edit button) had zero width after the 2FA column was added; the seven column widths now total 100%.
- Fixed `totp_static_security_test.php` so it no longer fails on installed trees that legitimately contain `storage/` and `config.php`.

# fnControl 1.1.2

- Added optional RFC 6238 TOTP two-factor authentication for all users, including administrators.
- Added encrypted TOTP secret storage using libsodium secretbox and a VM-local 32-byte key.
- Added 30-day trusted-device cookies, device management, anti-replay protection, and login throttling for failed second-factor codes.
- Added CLI-only TOTP recovery/reset command and read-only 2FA status in User Administration.
- Added migration `015_totp_2fa.sql`; existing migration 014 remains unchanged.

## 1.2.4-pl1 — Mobile table layout hotfix

- Scoped fixed table layouts and explicit column widths for Shipments, Loading and Users to desktop viewports (`min-width: 900px`).
- Restored full-width mobile data cells for the Loading and Shipments card layouts, preventing narrow, one-character-per-line content.
- Wrapped Shipments References, Pallets/Quantity and Date content in a single child container per cell so mobile CSS grid labels do not displace the cell content.
- Added Chromium mobile regression coverage using rendered, non-empty Loading and Shipments rows with at least two references; verifies every data cell is at least 150 px wide at 390 px.
- No database migration required.

## 1.2.5 — 2026-11-18

- Prevent correction of Loaded shipments for every role; direct correction requests now return the dedicated loaded-shipment message.
- Align and card-wrap Dashboard recent shipments, use fixed desktop columns, mobile two-line rows, and correct singular/plural pallet wording.
- Stabilize shipment action hover behavior and right-align the Actions heading.
- Let Admin assign active users as CMR creator and loading responsible person; separately record the authenticated user who performed the action.
- Add migration 019 for optional `printed_recorded_by` and `loaded_recorded_by` fields and idempotent customer-company comma normalization.
- Make the new code tolerate the recorded-by columns being absent if migration 019 fails.
- Fix Customers and Carriers table widths, action wrappers, button alignment, phone/email display, and search filters.
- Rename the database administration label to “Database” / “Banco de dados” without changing its route or permission key.
- Update CMR scale-Y and copies defaults to 1.00 and 1 respectively; existing saved settings are unchanged.
- Standardize shipment detail metadata, hide irrelevant cancellation/recorded-at fields, translate history events and loading details, normalize company names on save/import, and shorten the shipment list heading.

## 1.2.6-pl5

- Added CLI-managed protected user accounts through the `protected_user_logins` settings key.
- Protected accounts can be listed, added and removed with `bin/fncontrol-protect-user.php`; changes are recorded in History.
- Enforced server-side protection against other users changing protected account data, role, active status, permissions, temporary password or deleting the account.
- Added a lock indicator and disabled user-management controls for protected accounts in the Users interface.
- Preserved protection if the protected user changes their own login.

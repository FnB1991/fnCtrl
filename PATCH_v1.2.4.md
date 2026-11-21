# PATCH_v1.2.4 — fnControl 1.2.4

**Base:** fnControl 1.2.3 (installed production release)  
**Requires:** `1.2.3`  
**Version:** `1.2.4`  
**Migration:** none  
**Package type:** incremental; only changed/new files and release metadata are included.

## Summary

Version 1.2.4 addresses the production UI audit and carries forward the outstanding pagination and loading-time corrections. The highest-priority change is the Shipments action column: the row now contains only the primary Correct action and the ⋯ menu. Reprint, History, and Cancel are inside that menu. The menu is positioned against the viewport by the external `shipments.js`, so it remains visible and clickable even when the table wrapper scrolls.

## 1. Shipments action menu — priority fix

- Moved Reprint into the ⋯ menu alongside History and Cancel. The row itself contains only Correct (when permitted) and ⋯.
- Kept the action bar on one line with `flex-wrap:nowrap` and non-wrapping buttons.
- Changed the table wrapper from hidden horizontal overflow to `overflow-x:auto`.
- The menu uses fixed viewport positioning, recalculated on open, scroll, and resize. This prevents clipping by the table's scroll container and keeps the menu inside the viewport.
- The action cell allows visible overflow. The menu is independently stacked above the table.
- Changed shipment column widths to **12% / 22% / 18% / 11% / 9% / 12% / 16% = 100%** and removed the old desktop `min-width` rules that conflicted with fixed layout.
- The References heading stays on one line. Each reference is rendered on its own line and wraps at natural break opportunities, with `overflow-wrap:break-word` and `word-break:normal`.

A Chromium test generated 60 shipment rows and opened the ⋯ menu on every row at **1280, 1366, and 1920 px**. All 60 menus opened within the viewport at each width, and the Reprint menu action was clicked successfully.

## 2. Shipment pagination and filters

- Added server-side pagination with **50 shipments per page**.
- Page links preserve `q`, `status`, `period`, `date_field`, `from`, and `to`.
- The page number is normalized and clamped to the available page range.
- The total count is calculated from the filtered, distinct shipment set; pagination does not change dashboard KPI calculations.
- CSV export deliberately bypasses the `LIMIT` and exports the complete filtered result set.

## 3. Loading timestamp validation

The selected loading time has minute precision (`datetime-local`), while `printed_at` stores seconds. `mark_loaded()` now rounds `printed_at` down to the start of its minute before comparing. A loading timestamp equal to the print minute is accepted; a timestamp in an earlier minute is still rejected.

## 4. UI corrections

- **Checkboxes/radios:** reset global input sizing to 18 × 18 px, remove the inherited 44 px minimum height, and keep labels inline with their controls. `.dialog-fields .dialog-check` retains a 44 px row target.
- **Search filters:** desktop filter controls use a wrapping flex row with 160 px minimum field bases; the Search button stays aligned with the fields. The existing two-column mobile grid and full-row button remain in place below 900 px.
- **Dashboard:** KPI cards use a consistent number / label / secondary-line structure. Empty secondary lines reserve space so cards align.
- **Buttons:** button-style links and controls use inline-flex alignment, centered text, and no wrapping. Matrix actions wrap as a group on mobile without wrapping button labels.
- **Loading list:** the Carrier column is 28% of the fixed-width table; long carrier names truncate with an accessible `title`, and the Load button stays on one line. The `<td>` itself is not a flex container.
- **User list:** fixed column widths are 17 / 18 / 13 / 11 / 9 / 14 / 18 percent (100% total), and Edit/Delete remain side by side.
- All fixed-layout data tables now have explicit column widths totaling 100%, including Dashboard rankings (60 / 20 / 20) and the User Permission table (68 / 16 / 16).
- **New CMR:** the reference row number aligns with the input field.
- No table-cell `display:flex` rules were introduced; the loading and user action layouts use inner wrapper elements.

## 5. Button-style anchor audit

Ran the requested search across `app/views` and checked every `<a>` whose class list contains a `btn-*` class. All such anchors now also include the shared `.btn` class.

The anchors changed from the 1.2.3 baseline were:

| File | Location | Change |
|---|---|---|
| `app/views/users.php` | line 108 | Show/Hide deleted users: added `.btn` |
| `app/views/users.php` | line 114, matrix toolbar (top and bottom) | Cancel links: added `.btn` to both links |
| `app/views/update-database.php` | line 27 | Download backup: added `.btn` |

The static regression test scans all `app/views/*.php` and fails if a button-style anchor is missing `.btn`.

## 6. CSP and SVG sanitizer

- Restored the readable SVG sanitizer expression in `app/views/settings.php`: it rejects `<script`, event-handler attributes, `javascript:` URLs, and `<foreignObject`.
- `tests/csp_inline_handlers_test.php` now has an explicit allowlist entry for `app/views/settings.php`, because the literal sanitizer regex necessarily contains the strings being searched for. The allowlisted sanitizer is separately verified by `tests/settings_svg_sanitization_test.php` against safe and unsafe SVG samples.
- No inline scripts or inline `on*=` event handlers were added. The shipment menu behavior remains in the external `public/assets/shipments.js` file.

## 7. Database and updater

No migration is included. The patch does not alter the database schema or require a data backfill. `manifest.json` has `requires: "1.2.3"` and an empty migrations list. The updater does not need any new PHP migration hook.

## 8. Changed/new files in this incremental package

- `app/core/shipments.php`
- `app/views/dashboard.php`
- `app/views/loading.php`
- `app/views/settings.php`
- `app/views/shipments.php`
- `app/views/update-database.php`
- `app/views/users.php`
- `lang/en.php`
- `lang/nl.php`
- `lang/pt.php`
- `public/assets/app.css`
- `public/assets/shipments.js`
- `tests/csp_inline_handlers_test.php`
- `tests/pl2_visual_test.php`
- `tests/settings_svg_sanitization_test.php` (new)
- `tests/shipments_pagination_v124_test.php` (new)
- `tests/v124_chromium_browser_test.py` (new)
- `tests/version_sequence_test.php`
- `VERSION`
- `CHANGELOG.md`
- `CHECKSUMS.sha256`
- `PATCH_v1.2.4.md`
- `manifest.json`

`manifest.json` lists every payload file in the ZIP with its SHA-256. As in the existing updater format, the manifest is the package control file and is not self-hashed; it is the sole ZIP entry not listed inside its own `files` array. No unlisted payload files are included.

The package does not contain `config.php`, `storage/`, `install.lock`, or `public/install/`. No migration SQL is present.

## 9. Tests run

- **PHP test suite: 46/46 passed**, including the existing suite and the new pagination and SVG sanitizer tests.
- **PHP lint:** all changed PHP source and test files passed `php -l`.
- **CSP static test:** passed; no inline event attributes or `javascript:` URLs were found in the scanned PHP sources outside the explicit SVG sanitizer allowlist.
- **Chromium 1.2.4 test:** passed. The ⋯ menu was opened on all 60 rendered rows at 1280, 1366, and 1920 px; menu bounds stayed within the viewport; Reprint was clickable; desktop filters remained on one line; the 390 px shipment view had no horizontal page overflow; checkbox/radio dimensions stayed within 20 px at 390 and 1280 px.
- **Chromium 1.2.3 regression smoke test:** passed for Dashboard, Loading, and CMR preview at 390, 768, and 1280 px, with no browser console errors or CSP violation events.
- **JavaScript syntax:** `public/assets/shipments.js` passed `node --check`.
- **Package integrity:** ZIP/manifest/checksum validation is run against the final archive before delivery.

## 10. Production verification still required

The production database and browser session were not available to this build environment. After taking a backup and installing the patch through the normal updater, verify:

1. The ⋯ menu on real shipment rows, including rows at the top and bottom of the visible list, and confirm Reprint, History, and Cancel according to each user's permissions.
2. Pagination with combinations of `q`, `status`, `period`, `date_field`, `from`, and `to`; confirm CSV export includes all matching records, not just the current page.
3. Dashboard KPI counts still match the full filtered destination list.
4. A loading confirmation in the same minute as `printed_at` is accepted, while a prior minute is rejected.
5. Checkboxes/radios and the User Administration action column at 1280 px and 390 px on the production browser.

# fnControl v1.2.6-pl1 — Incremental Patch

**Requires:** `1.2.6`  
**Version installed by this patch:** `1.2.6-pl1`  
**Type:** incremental patch, no database migration  
**Database schema changes:** none  
**Migration list:** empty

## Scope

This patch implements only the items in `fnControl_SPEC_v1.2.6-pl1.md`. It does not change the CMR PDF generator, CMR field positions, shipment snapshot logic, shipment snapshot values, or the database schema.

## 1. OpenStreetMap customer verification

- Every Nominatim search now includes `accept-language=en`.
- The country name is resolved from the existing `country_iso_map()` used by `country_iso()`. No second country-name list was introduced. OSM's localized `address.country` text is not copied into customer data.
- Postcode/city output uses the database convention `postcode - city` for every country. GB postcodes are uppercased, for example `CV5 9PF - Coventry`.
- If the returned street and house number are equivalent to the entered value without considering case, the original entered street is retained. This preserves suffixes such as `21A` rather than replacing them with `21a`.
- Comparison normalizes case, accents, repeated whitespace, hyphens and commas. When all compared values are equivalent, no review is shown and the customer is marked verified directly with source `osm` (or the available combined source when VIES also verified the record).
- A review is shown only for actual differences. Changed fields are highlighted with a pale yellow background; unchanged fields are muted grey.
- The Customers review panel is request-scoped. It clears after accepting/keeping a suggestion, using Cancel, or navigating/searching away.
- The same changed-field highlighting is used by the new-shipment customer review panel.

### Production regression: 7Digits B.V.

Input values:

- Street: `Boezemweg 21A`
- Postcode/city: `2641 KG - Pijnacker`
- Country: `Netherlands`
- ISO: `NL`

Mocked OSM values:

- Country: `Nederland`
- Street number: `21a`
- Postcode/city: `2641 KG Pijnacker`

Expected and tested result: **no differences**, retain the entered formatting and mark the address verified without displaying the review panel.

A second test returns postcode `2642 KG` and verifies that only `postcode_city` is marked as different, displayed as `2642 KG - Pijnacker`.

## 2. Customers and Carriers action buttons

- Removed the fixed desktop widths that clipped localized button labels.
- Action buttons use automatic width, `min-width:64px`, horizontal padding of `10px`, and 12px text.
- The Actions column uses 18% of the table width. Customer Street/Postcode and Carrier Notes widths were reduced proportionally so each table still totals 100%.
- Action cells and button rows use `white-space:nowrap`.
- Added a Chromium test that renders Customers and Carriers in EN/PT/NL at 1280px and fails if any action button has `scrollWidth > clientWidth`.

## 3. What’s new and updater dates

- Release dates are resolved at runtime only from successful `applied` entries in `update_history_file()` (`storage/history/updates.json`).
- The changelog data file contains no hardcoded release dates. If the updater log has no entry for a version, the UI displays the localized “Data not recorded” text.
- Corrected the 1.2.0 text to “Novo: Primeira versão oficial em produção.” and included uppercase references/PO and the fix for creating a shipment for a recipient not yet registered as a customer.
- Added the requested 1.2.4 correction note for checkboxes, buttons and dashboard cards.
- Added the 1.2.6 improvement note for the footer/version and What’s new link.
- Added this `1.2.6-pl1` release to the What’s new list. Its date is also sourced from the updater log after installation.

## 4. Page setup details

- The Label logo preview and Remove logo button now sit together in a compact row. The button uses the normal secondary small-button style rather than stretching across the card.
- The X-scale label now follows the same default-value convention as Y-scale: `(default 1.00)` / `(padrão 1,00)` / `(standaard 1,00)`.
- Save and label-test actions remain grouped in the same actions row and use the existing spacing.

## Files changed

- `VERSION`
- `manifest.json` (generated release manifest; `requires=1.2.6`, no migrations)
- `CHECKSUMS.sha256`
- `CHANGELOG.md`
- `app/core/customer_verification.php`
- `app/core/helpers.php`
- `app/data/changelog.php`
- `app/views/changelog.php`
- `app/views/customers.php`
- `app/views/new.php`
- `app/views/page-setup.php`
- `lang/en.php`
- `lang/nl.php`
- `lang/pt.php`
- `public/assets/app.css`
- `tests/v126_customer_verification_test.php`
- `tests/v126_page_setup_changelog_test.php`
- `tests/v126_dashboard_page_setup_browser_test.py`
- `tests/v126pl1_customer_carrier_buttons_browser_test.py` (new)
- `tests/v126pl1_contract_test.php` (new)

## Validation

The release package is generated with `requires=1.2.6`, `version=1.2.6-pl1`, `migrations=[]`, `delete=[]`, and SHA-256 for every payload file. No `config.php`, `storage/`, install lock, or installer files are included.

The full validation results are recorded in the accompanying CHANGELOG and final delivery summary. No production database migration or live external verification request is performed as part of local testing.

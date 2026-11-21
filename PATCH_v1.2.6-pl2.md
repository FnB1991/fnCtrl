# fnControl v1.2.6-pl2 — Incremental Patch

**Requires:** `1.2.6-pl1`  
**Version:** `1.2.6-pl2`  
**Type:** incremental patch, no database migration  
**Migrations:** `[]`

## Scope and invariants

This release implements the supplied `fnControl_SPEC_v1.2.6-pl2` and uses the complete `1.2.6-pl1` source tree as its base.

- CSP remains self-only; no inline scripts or inline event attributes were added.
- New JavaScript is in external files.
- CSS additions are appended to `public/assets/app.css`.
- No `config.php`, `storage/`, `install.lock`, or `public/install/` content is included in the package.
- The CMR PDF generator, CMR print positions, shipment snapshot logic and stored snapshot values were not modified.
- No database migration is included.

## 1. List filters

The GET filter forms in Customers, Carriers, Shipments and History now submit to `index.php` and include the correct hidden `p` value. The filter forms reset pagination to page 1. Shipment filters retain the existing period and date/status values. The static contract test scans every view form that uses GET semantics and fails if it lacks `name="p"`.

## 2. Global search

The top search now routes to `p=search`. The new search page:

- Searches shipments by SH, company, planned/loaded carrier, CRN/reference and PO.
- Searches customers by company, street, postcode/city, country, ISO and VAT.
- Searches carriers by name, contact, phone and email.
- Uses the existing MySQL `utf8mb4_unicode_ci` collation for case- and accent-insensitive matching.
- Requires at least two characters and limits each group to 10 displayed results while showing the total count.
- Shows only groups the current user is permitted to view.
- Provides a filtered “View all (N)” link for each group.
- Opens customer/carrier edit screens and shipment detail screens from individual results.
- Sends an exact SH match directly to its shipment detail.
- Stacks result groups on mobile.

The list pages were aligned with the global search fields so the “View all” result remains filtered by the same query.

## 3. Shipment action menus

`public/assets/shipments.js` now closes all other `.shipment-more` details when one opens, closes menus on outside click and Escape, restores focus to the originating summary, and closes open menus on resize. Existing scroll repositioning remains. The menu label now uses the verb “Reprint” / “Reimprimir” / “Opnieuw afdrukken”.

## 4. CRN format

All EN/PT/NL language strings now show the separator-free official format `AAMMNNRnnnnnn`, including the example `2610NNR370001` and validation message. The existing `normalize_crn()` behavior is unchanged, so pasted spaces and separators continue to be normalized rather than rejected.

## 5. Customer and carrier return context

Customer and carrier edit, verification, toggle and import forms carry `return_q`, `return_active` and `return_page`. The server validates these values (bounded query length, allowed active values and integer page >= 1) and constructs only an internal `app_url()` destination; no free-form return URL is accepted. Customer and carrier rows have stable IDs and receive a short pale-yellow highlight after returning. Customer edit links retain the current query, active filter and page.

## 6. Update confirmation dialogs

The update plan now presents a single left-aligned “Apply update…” action. Applying and reverting open confirmation dialogs with the version summary, backup reminder, migration list where applicable, admin password and acknowledgement checkbox. The CONFIRM button remains disabled until both password and acknowledgement are present. `public/assets/system-update.js` handles the interaction. Server-side password and acknowledgement checks remain in place; rollback now also requires the acknowledgement flag.

## 7. fnCtrl visual identity

- Added the supplied `fnctrl-mark.svg`, `fnctrl-mark-light.svg`, `fnctrl-mono.svg`, `fnctrl-icon.svg`, 192/512 icons and Apple touch icon under `public/assets/img/brand/`.
- Replaced root `favicon.svg` and `favicon.ico`; added supplied favicon PNG sizes.
- Added `public/site.webmanifest` with `fnControl` / `fnCtrl`, app icons, Navy theme color, Cloud background and standalone display.
- Added favicon, fallback ICO, Apple touch icon, manifest and theme-color metadata to authenticated pages and login.
- Sidebar uses the light mark with an HTML `fnCtrl` wordmark and the English slogan. A configured system logo continues to replace the mark.
- Login uses the centered mark/divider/wordmark lockup; the mobile top bar uses the light mark and short wordmark.
- Replaced the purple accent palette with the supplied Navy/Teal/Mint/Cloud tokens, adjusted table header/hover and printed pill colors, and set dashboard chart series to Navy (Created) and Teal (Loaded).
- Primary button and link text contrast were checked in Chromium at >= 4.5:1.
- Removed `public/assets/img/fncontrol-icon.svg` after replacing all application references; the manifest deletes that obsolete path.
- Product name remains `fnControl` in interface text; `fnCtrl` is reserved for the mark/wordmark. CMR and shipping labels continue to use the configured sender logo and are unchanged.

## 8. What’s new

Added the `1.2.6-pl2` entry in EN/PT/NL. Its release date is `null` in the release data and is resolved only from successful updater history at runtime. No release date is hardcoded.

## Files changed

See the package manifest for the complete SHA-256 file list. Main changes include:
- `app/core/render.php`
- `app/views/{carriers,customers,history,loading,search,settings,shipments,system-update}.php`
- `app/data/changelog.php`
- `lang/{en,nl,pt}.php`
- `public/assets/app.css`
- `public/assets/shipments.js`
- `public/assets/system-update.js` (new)
- `public/assets/return-highlight.js` (new)
- supplied brand assets, root favicons and `public/site.webmanifest`
- `public/index.php`, `public/login.php`, `VERSION`, `CHANGELOG.md`
- regression tests under `tests/`

## Validation

- PHP lint: all PHP source and test files pass.
- PHP regression suite: 56/56 tests pass.
- JavaScript syntax: all external asset JS files pass `node --check`.
- Chromium: Customers and Carriers action buttons have no clipped labels in EN/PT/NL at 1280 px (`scrollWidth <= clientWidth`).
- Chromium: opening three shipment menus sequentially leaves only one open; outside click and Escape close it and Escape restores focus.
- Chromium: primary button and link text contrast >= 4.5:1.
- Chromium: update confirmation requires both password and acknowledgement; search result groups stack on mobile without horizontal overflow.
- CSP static checks pass; no inline event attributes or inline JavaScript were added.
- Manifest/ZIP integrity is verified against SHA-256.
- No live database update or production-side migration was executed.


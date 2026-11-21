# fnControl patch v1.2.6-pl3

**Requires:** `1.2.6-pl2`  
**Version:** `1.2.6-pl3`  
**Type:** incremental patch, no database migration.

## Scope implemented

### 1. WCAG contrast and navigation
- Sidebar navigation text is light gray (`#D5DEE7`), icons use `#AFC0CF`, active/hover states use white text, and section labels use `#9FB0C1`.
- The sidebar wordmark remains white/Mint on Navy; mobile navigation, language/profile links and footer retain readable contrast.
- Focus indicators use Teal (`#087F8C`) on light surfaces and Mint-bright (`#22CCAA`) inside the Navy sidebar.
- Form control borders use `#8794A2`. This is slightly darker than the suggested `#8A97A5`, because a measured sRGB contrast check put the latter just below 3:1 against white.
- Added translated skip-to-content links as the first body element, targeting `main#main`, including login.
- Replaced the remaining purple manual-panel border with `#B7DCD8`.

### 2. Shipment action menu
- The open menu is portaled to `document.body`, preventing sibling shipment rows from painting over it or intercepting its items.
- Only one shipment menu can remain open.
- Outside click and Escape close the menu; Escape restores focus to its summary.
- On fine-pointer devices, leaving the menu/button region closes it after 400 ms. Touch devices retain outside-click/Escape behavior.
- Opening moves focus to the first actionable item; Arrow Up/Down navigate between menu actions.
- The menu is repositioned on scroll and closed on resize.

### 3. OSM house-number handling
- Added parsing for house numbers before or after the street name, including suffix letters, ranges, `bis`/`ter` and `Unit N` forms.
- If OSM returns a street but no `house_number`, the comparison is made against the street name only. If it matches, the complete typed street including its house number is preserved and `verified_source` is `osm-street`.
- If OSM returns a different street without a house number, the typed house number is appended/prepended in the same order used by the operator. A suggestion never drops a typed house number.
- If OSM returns a house number, the suggestion follows the operator's original number-before-street or street-before-number order.
- Country names continue to come from fnControl's existing `country_name_from_iso()` mapping. No second ISO country list was introduced.

### 4. Automatic customer creation from New CMR
- Removed the `save_customer` checkbox from the New CMR form in EN/PT/NL. The optional VAT field remains.
- When creating a CMR, the system looks for a matching customer using raw and comma-normalized street/postcode-city combinations. Existing customers are linked without re-verification.
- If no matching customer exists, online verification runs before shipment creation when enabled. Differences show the existing review step; matching values save directly; service failure remains non-blocking.
- The new customer is created in the same database transaction as the shipment, with normalized customer address fields, country/ISO, optional VAT and available verification metadata. The shipment's address snapshot remains based on the original submitted data.
- `shipments.create` is sufficient for this automatic customer creation; no `customers.edit` permission is required. Customer maintenance/import permissions are unchanged.
- A `Customer created` history event records `created automatically by SH {sh}` under the CMR user's identity. A discreet translated confirmation identifies the newly saved customer.

### 5. CMR correction behavior
- If the corrected address matches an existing customer, the shipment links to that customer.
- Otherwise, the current customer is updated only if its history proves it was automatically created by this same SH and no other shipment uses it. The update is recorded as `Customer updated (correção do SH {sh})`.
- In all other cases, a new customer is created and linked. The original shared customer record is not modified.
- The same path applies to manual SH and Amazon CMRs.

### 6. Language-change audit
- No language-switch behavior was changed because the inspected code changes `users.language`/session language only when a valid `lang` query parameter is present. The visible EN/PT/NL controls are the explicit language-switch links; expired-session redirects carry the current document language.
- Normal page navigation and the global search do not add a `lang` parameter. No silent language mutation path was found in the inspected page/search flow.

## Database and compatibility
- `migrations` is an empty array. No SQL migration is included or required.
- Existing customer metadata columns are used only through the existing column guards.
- No database schema change is introduced.
- The CMR PDF generator and its field-position data are not included in this patch.
- Shipment snapshot fields and snapshot construction are unchanged; only customer linking/creation within the existing shipment transaction is updated.

## Validation performed

- PHP lint: **112 files passed**.
- PHP test suite: **58 test files passed**.
- JavaScript syntax: **9 asset files passed `node --check`**.
- Chromium targeted regressions passed:
  - Existing shipment menu / brand regression.
  - Update confirmation and global search regression.
  - WCAG navigation/text contrast regression in EN/PT/NL at 1280 px and 390 px, including field border and focus checks.
  - Shipment menu portal, stacking, focus, arrow navigation, Escape, and 400 ms pointer-leave regression.
  - Dashboard/loading/CMR preview smoke test with CSP event monitor at 390/768/1280 px.
- CMR v1.2.2 regression test passed, including the assertion that the shipment snapshot remains raw while the customer record is normalized separately.
- OSM mock tests passed for: street-only match preserving `Boezemweg 21A` with `osm-street`; prefix-number ordering for `24 Rue Montgallet`; and a different street retaining the typed number.
- No production database transaction or live Nominatim/VIES request was executed in this build environment.

## Package contract
- `requires`: `1.2.6-pl2`
- `version`: `1.2.6-pl3`
- `migrations`: `[]`
- `delete`: `[]`
- No `config.php`, `storage/`, `install.lock` or `public/install/` files are included.

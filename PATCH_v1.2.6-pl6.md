# fnControl v1.2.6-pl6

**Requires:** `1.2.6-pl5` installed  
**Type:** incremental patch  
**Database migrations:** none

## Scope and exclusions

This patch implements all four outstanding items in the pl6 specification. It does not alter CMR PDF generation, PDF templates, shipment snapshot fields, or shipment snapshot behavior. It adds no database migration and does not include `config.php`, `storage/`, `install.lock`, or installer files.

## Item 1 — Mobile “More” menu layout

**Implemented**
- Overrides the inherited mobile bottom-navigation column layout only within `.mobile-more-sheet`.
- More-sheet links and action buttons use horizontal flex layout, left alignment, a 48 px minimum row height and a 20 px fixed icon column.
- The language segmented control is excluded using its actual `.mobile-language-segment a` selector.
- The bottom navigation itself remains unchanged.

**Files changed**
- `public/assets/app.css`
- `tests/v126pl4_mobile_more_browser_test.py`

**Test**
- `v126pl4_mobile_more_browser_test.py` (Chromium, 390 px, EN/PT/NL). It asserts `flex-direction: row`, `icon.right <= label.left`, vertical center difference <= 4 px, no overlap between consecutive rows, and `scrollHeight <= clientHeight + 1`. It also confirms the language segment dimensions.

## Item 2 — Customer verification navigation and inline result

**Implemented**
- Customer and carrier POST forms now have explicit list-page actions without a fragment.
- When suggestions require review, the panel renders as `#verification-review`; the external customer script scrolls to it and focuses “Use suggestion”.
- `return-highlight.js` exits when the review panel is present, so a stale `#customer-<other id>` cannot steal the scroll.
- When verification has no review panel, the redirect preserves the current customer filters and page and returns to `#customer-<id>`, with a fixed allowlisted `verify_result` and matching `verify_id`.
- The result is rendered directly beneath the matching row, in addition to the regular flash message, and can be dismissed or auto-dismisses.
- “Use suggestion” and “Keep mine” return to the affected customer row with an inline result.

**Files changed**
- `app/views/customers.php`
- `app/views/carriers.php`
- `public/assets/customers.js`
- `public/assets/return-highlight.js`
- `tests/v126pl6_customer_verify_fragment_browser_test.py`

**Tests**
- `v126pl6_customer_verify_fragment_browser_test.py` (Chromium): starts from a URL already containing `#customer-77`, checks the explicit form action, and verifies the review panel receives scroll and focus rather than the previous customer row.
- `v126pl4_customer_no_result_test.php`: confirms valid no-result responses remain distinct from technical failures.

## Item 3 — Reversible customer and carrier History

**Implemented**
- Added `audit_party_change()` to store the complete before/after record payload and an entity identifier in History details.
- Customer audit payload includes all required fields: `company`, `street`, `postcode_city`, `country`, `country_iso`, `vat_number`, `active`.
- Carrier audit payload includes `name`, `contact`, `phone`, `email`, `notes`, `active`.
- Events are recorded for customer and carrier creation, edit, active/inactive toggle, and CSV import. CSV import records a separate event for every created or updated record.
- Automatic customer creation and automatic update from CMR correction also record complete before/after payloads, retaining the related SH on the History event.
- History timeline renders field-by-field `before → after` changes, including VAT and active status. The full address values remain available in the event payload for recovery.

**Files changed**
- `app/core/helpers.php`
- `app/core/shipments.php`
- `app/views/customers.php`
- `app/views/carriers.php`
- `app/views/history.php`
- `lang/en.php`
- `lang/pt.php`
- `lang/nl.php`
- `tests/v126pl6_party_audit_test.php`
- `tests/v126pl6_party_history_contract_test.php`

**Tests**
- `v126pl6_party_audit_test.php`: edits a test customer #42 and verifies the event contains the exact full before/after values for all seven required customer fields, sufficient to reconstruct the previous record.
- `v126pl6_party_history_contract_test.php`: checks customer/carrier CRUD, import and CMR audit hooks plus History field rendering.

## Item 4 — Technical OSM/VIES failure reasons and Nominatim pause

**Implemented**
- History failure details now include a bounded technical reason such as `http_403`, `http_429`, `http_503`, `timeout`, `dns`, `tls`, `json_invalid`, or `transport`. Response bodies are never copied into History.
- Nominatim HTTP 403 and 429 responses write a 10-minute pause timestamp to `storage/verification/nominatim.pause`.
- While the pause is active, OSM is not queried again and the translated “Address service temporarily unavailable” message is returned.
- VIES transport/HTTP/JSON failures also record technical reasons; the Nominatim pause applies only to OSM.

**Files changed**
- `app/core/customer_verification.php`
- `lang/en.php`
- `lang/pt.php`
- `lang/nl.php`
- `tests/v126pl6_osm_failure_test.php`
- `tests/v126_customer_verification_test.php` (updated to assert that timeout is recorded as a technical reason without response-body leakage)

**Test**
- `v126pl6_osm_failure_test.php`: simulates an OSM 429, checks `http_429` in History without response-body leakage, verifies the 10-minute pause and confirms a second click does not retry.

## Regression and security checks

- `v126pl5_protected_user_test.php` was rerun and passed all 11 checks.
- `pl6_static_test.php` passed all 17 checks.
- `csp_inline_handlers_test.php` passed.
- PHP syntax checks passed for all modified PHP and language files.
- Chromium mobile geometry test passed at 390 px in EN/PT/NL.
- Chromium stale-fragment verification test passed.
- `v126pl4_customer_no_result_test.php` passed.
- `v126pl6_party_audit_test.php` passed.
- `v126pl6_osm_failure_test.php` passed.

## Package contract

- `version`: `1.2.6-pl6`
- `requires`: `1.2.6-pl5`
- `migrations`: `[]`
- `delete`: `[]`
- SHA-256 manifest covers every ZIP payload file. No configuration, storage, installation lock, or installer files are included.

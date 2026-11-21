# fnControl 1.1.1-pl6

**Requires:** `1.1.1-pl5`  
**Database migrations:** none (`manifest.migrations: []`)  
**Base:** exact production patch `1.1.1-pl5` (SHA-256 `35ea3a921fcf2bf3ea7ea8dfb6ef98d11fced049868679520cede98bf6460062`)

## Changes

1. **Login-attempt retention**
   - `login_attempt_cleanup()` now deletes rows older than `INTERVAL 30 DAY`.

2. **External JavaScript and no executable inline scripts**
   - Added `public/assets/shipment-form.js`, `shipments.js`, `customers.js` and `update-database.js`.
   - Updated the four corresponding views to load their scripts with `asset_url()` and `defer`.
   - Moved all PHP-provided labels/configuration into escaped `data-*` attributes on the form or page root. No PHP values are concatenated into JavaScript.
   - The correction form is initialized through `window.fnShipmentForm.init(root)`, which is idempotent. The Shipments page loads this asset before `shipments.js` and calls the initializer after inserting the partial.
   - `new.php?partial=1` emits only the correction HTML and data attributes. It emits no script element.
   - Removed `runScripts()` and the script-cloning behavior from the correction/history AJAX flow.
   - Removed the `csp-nonce` meta element from `app/core/render.php` and `public/login.php`.

3. **CSP transition preparation**
   - CSP remains **Report-Only**.
   - `script-src` is now only `'self'`; no nonce is included.
   - `csp_nonce()` remains available for compatibility but is no longer used by the views.
   - Added `define('CSP_ENFORCE', false)`. If deliberately enabled in a future release, the full policy (including `frame-ancestors 'self'`) is sent as `Content-Security-Policy`. It remains `false` in PL6.

## Files and deployment

- Requires the exact installed version `1.1.1-pl5`.
- No schema change and no migration is declared.
- No `config.php`, `storage/`, `install.lock` or `public/install/` content is included.
- `manifest.json` declares every ZIP member except itself, with SHA-256 values. `CHECKSUMS.sha256` contains the full-tree file checksums.

## Validation performed

- PHP lint: **71 PHP files**, no syntax errors.
- JavaScript syntax: all packaged `public/assets/*.js` files passed `node --check`.
- PHP suite: all PHP test files passed, including the 519 EN/PT/NL translation-key references.
- Rendered-view tests: **5/5** passed with deterministic PDO fixtures, including `new.php?partial=1` with no `<script>` element.
- PL6 static security contract: **17/17** checks passed.
- PL5 security regression contract updated for PL6: **28/28** checks passed.
- Administration view/action suite: **42/42** passed.
- Chromium interaction smoke test passed for correction open/edit/save, 422 validation rendering, 409 rejection message, History, Reprint, Cancel, New CMR reference add/remove, Customers and Update Database.
- Chromium responsive checks passed at **390, 768 and 1280 px** for Shipments, Customers, New CMR and Update Database, with no horizontal overflow.
- Chromium test captured **zero `securitypolicyviolation` events and zero console/page errors** during the fixture interactions.
- A PHP built-in-server request, inspected with `curl -D`, returned the runtime `Content-Security-Policy-Report-Only` header with `script-src 'self'` and no nonce; the normal `Content-Security-Policy` header retained `frame-ancestors 'self'`. The test endpoint correctly returned 503 because no production `config.php` was present.
- ZIP manifest and SHA-256 validation passed; simulated installation from the PL5 tree passed.

### Chromium environment limitation

The managed Chromium environment has a URL blocklist that prevents navigation to HTTP and `file://` URLs. Therefore the browser interaction test used the PHP-rendered fixture HTML and the exact external JavaScript source executed through CDP evaluation. This exercised the UI and AJAX behavior, but it did **not** independently verify delivery of the actual HTTP `Content-Security-Policy-Report-Only` response header in Chromium. The runtime response headers were separately checked with PHP built-in server + `curl`; the header policy and `CSP_ENFORCE` switch were also checked statically in the application source. After deployment, inspect the real response headers and CSP reports before considering enforcement.

## Production validation still required

After installing PL6 in production, verify:

1. `Content-Security-Policy-Report-Only` contains `script-src 'self'` and no nonce.
2. `Content-Security-Policy` continues to contain `frame-ancestors 'self'` while `CSP_ENFORCE` is `false`.
3. Correct shipment, submit a valid correction, and verify the dialog closes and the list reloads.
4. Confirm validation errors remain inside the dialog and a shipment that became Cancelled/Loaded is rejected with the server message.
5. Review browser/server CSP reports. Do not enable enforcement until production reports are clean.

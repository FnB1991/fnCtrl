# fnControl 1.1.1-pl5

**Requires:** `1.1.1-pl4`  
**Database migrations:** none (`manifest.migrations: []`)  
**Base:** production release `1.1.1-pl4`

## Security and maintenance changes

1. **CSP nonce (Report-Only)**
   - Generate a per-request nonce with `random_bytes(16)` and expose it through `csp_nonce()`.
   - Send the requested `Content-Security-Policy-Report-Only` directives, including `script-src 'self' 'nonce-…'`.
   - Keep `frame-ancestors 'self'` in the normal `Content-Security-Policy` header.
   - Add the nonce to every inline script in Customers, New Shipment, Shipments and Update Database. The page exposes its per-request nonce for same-document partials; shipment and correction partial-script loaders reuse that parent nonce when recreating scripts.

2. **Response headers**
   - Add `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()`.
   - Add `Cross-Origin-Opener-Policy: same-origin`, `X-Robots-Tag: noindex, nofollow` and `X-XSS-Protection: 0`.

3. **Session cookie**
   - Session name is `__Host-fnc`.
   - Cookie is always Secure, HttpOnly, SameSite=Lax, path `/`, with no Domain attribute.

4. **Inter font files**
   - Replace the multiple font faces with one Inter Variable face (`font-weight: 100 900`).
   - Remove `Inter-SemiBold.woff2`, `Inter-Bold.woff2` and `Inter-ExtraBold.woff2` through the manifest delete list.
   - The preload URL is exactly `assets/fonts/Inter-Variable.woff2`, without a query string, matching the CSS font URL.

5. **Public installer removal**
   - Delete `public/install/index.php` through the manifest.
   - During update application, remove a legacy `public/install/install.lock` if present and remove the now-empty installer directory.
   - Bootstrap now fails closed with HTTP 503 when `config.php` is absent; it no longer redirects to the removed installer.
   - No `config.php`, `storage/` content or `install.lock` is packaged.

6. **Missing shipment PDF**
   - CMR and label PDF endpoints return HTTP 404 with the translated `err_shipment_not_found` message when the SH does not exist. No exception is thrown for this condition.

7. **Application paths in history**
   - New update-history records store paths relative to the application root.
   - Existing history entries, timeline details, system-update notes, error messages and update-history details are sanitized for display so the app's absolute filesystem root is not exposed.

8. **Password autocomplete**
   - Login uses `username` and `current-password`.
   - Password changes use `current-password` for the existing password and `new-password` for both new-password fields.
   - User creation uses `new-password`; system-update password confirmations use `current-password`.

9. **Login-attempt retention**
   - The existing `login_attempt_cleanup()` routine now deletes `login_attempts` rows older than 90 days. It continues to run in the existing login flow.

## Migrations

No schema change is required. Existing migration `013_roles_user_admin.sql` is not modified or re-run by this patch. No migration is declared.

## Tests executed

- PHP lint: **72 PHP files**, no syntax errors.
- PHP test suite: **25/25 test files passed**.
- `lang_keys_test.php`: EN/PT/NL key sets match; all **519** literal translation references exist.
- Administration view/action suite: **42/42** passed, including Update Database, System Update, History, user dialogs and login paths.
- Simulated view rendering: **8/8** passed, including Customers, New Shipment, Shipments and Password.
- PDF missing-SH tests: CMR and Labels both returned translated HTTP 404 without throwing.
- PL5 security contract test: **33/33** checks passed.
- Existing visual regression checks: **19/19** passed.
- Chromium responsive/browser checks passed at **390, 768 and 1280 px**; the existing top-bar shortcut test also passed.
- CSS parser: one Inter Variable `@font-face`; no CSS parse errors.
- ZIP manifest test: every packaged file is declared and SHA-256 verified; no prohibited config/storage/install-lock files.
- Full-tree `CHECKSUMS.sha256` verification passed.

## Production validation still required

Tests were run against the PL4 source and deterministic simulated database fixtures. They do not represent a live production database deployment. After installing the patch, verify response headers and the `__Host-fnc` cookie over HTTPS, confirm the removed installer URL returns 404, and check one real missing-SH PDF request. CSP is intentionally Report-Only in this release, so review browser/server CSP reports before considering enforcement.

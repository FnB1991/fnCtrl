# fnControl 1.1.1-pl7

**Requires:** `1.1.1-pl6`  
**Base:** exact PL6 patch ZIP, SHA-256:

`e10f47ba76176d7fe1c9861a6dd970924ae36684a1fe4b29dda109e3221daa6f`

**Migrations:** none (`migrations: []`)

## Scope

This is a minimal CSP configuration patch. It changes only CSP header selection, the sample configuration, and regression tests.

### CSP configuration

- `app/core/bootstrap.php` now loads `config.php` before sending the configured CSP headers.
- The setting is read as:

  ```php
  $enforce = (bool)($GLOBALS['CONFIG']['csp_enforce'] ?? true);
  ```

- When `csp_enforce` is absent or `true`, the complete policy is sent in `Content-Security-Policy`, and no `Content-Security-Policy-Report-Only` header is sent.
- When `csp_enforce` is `false`, PL6 diagnostic behavior is retained: the normal CSP contains only `frame-ancestors 'self'`, and the complete policy is sent in `Content-Security-Policy-Report-Only`.
- If `config.php` is missing, the HTTP 503 path sends the complete policy directly before exiting.
- The policy is unchanged from PL6:

  ```text
  default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'
  ```

- `CSP_ENFORCE` is removed. `csp_nonce()` remains for compatibility.
- `Permissions-Policy`, `Cross-Origin-Opener-Policy`, `X-Robots-Tag`, and `X-XSS-Protection` are unchanged.

### Sample configuration

`config.sample.php` documents:

```php
// false = só relatório (Report-Only), usar apenas para diagnóstico
'csp_enforce' => true,
```

## Tests and validation

- PHP lint: 72 PHP files passed.
- Complete PHP test suite: all test files passed, including PL5/PL6 regressions, view rendering, administration actions, and PL7 CSP static checks.
- `lang_keys_test.php`: EN/PT/NL key parity passed; 519 literal translation keys validated.
- Chromium PL6 regression test: Correct dialog/save, 422/409 handling, History, Reprint, Cancel, New CMR reference add/remove, Customers, and Update Database passed.
- Chromium observed zero `securitypolicyviolation` events and zero console/page errors; responsive checks passed at 390, 768, and 1280 px.
- Environment note: managed Chromium blocks HTTP and `file://` navigation. The regression test executed rendered PHP fixtures and the exact external JS sources via CDP evaluation. It therefore validates the interaction flows and absence of observed policy events, but does not independently verify delivery of HTTP CSP response headers.
- PL7 static tests verify config-load/header order, default enforcement when the key is absent, the `false` Report-Only branch, exact policy text, the 503 path, sample config, and unchanged security headers.

## Installation

Apply this patch to fnControl `1.1.1-pl6`. No SQL migration is required. Existing `config.php` files without `csp_enforce` default to enforcement. Set `'csp_enforce' => false` only when temporarily diagnosing CSP violations, then restore `true`.

The patch does not include `config.php`, `storage/`, `install.lock`, or `public/install/`.

# 06 — Secrets and exposure

Audited build: FnB1991/fnCtrl `1382fd72c8dfc311bce74d32a9eb91291c5484f5` (2.12.0), harness install at `/srv/fnctrl`
(nginx config = `release/production/nginx-example.conf`, docroot `public/`). Production was NOT accessed.

Evidence: `evidence/06-http-exposure.txt`, `evidence/06-permissions-secrets.txt`, `02e-gitleaks.txt`, `02f-dangerous-grep.txt`.

## 6.1 Secrets location

| Item | Result | Status | Evidence |
|---|---|---|---|
| `.env` | The app has no `.env`; configuration is `config.php` in the app root, one level above the docroot `public/`. | VERIFIED (harness) | `06-http-exposure.txt` (`/.env` 404, `/config.php` 404, `/../config.php` 400, `/%2e%2e/config.php` 400) |
| `config.php` (DB password, app settings) | Plain-text PHP array, outside the docroot, mode 640 `fnctrl:fnctrl`. | VERIFIED (harness) | `06-permissions-secrets.txt` |
| TOTP encryption key | `storage/secrets/totp.key`, mode 600, dir 700. | VERIFIED (harness) | `06-permissions-secrets.txt` |
| Backups | `storage/backups/` mode 750, files 640; not under the docroot. Harness backups are NOT encrypted (no public key configured); production is encrypted since 2026-12-04 per project notes = NOT VERIFIED here. | VERIFIED (harness) / NOT VERIFIED (prod) | `08-backup-restore.txt` (manifest `"encrypted": false`) |
| Production paths, CloudPanel docroot setting | Not inspected. Whether the prod vhost docroot is `public/` and not the app root is the single most important exposure condition. | NOT VERIFIED | — |

## 6.2 HTTP exposure (anonymous probes, harness)

42 paths probed (`evidence/06-http-exposure.txt`):

- `.git/HEAD`, `.git/config`, `.env`, `config.php`, `composer.*`, `VERSION`, `CHANGELOG.md`, `storage/**`, `tests/`, `vendor/`,
  `sql/schema.sql`, `backup.sql`, `dump.sql.gz`, `phpinfo.php`, `info.php`, `test.php`, `adminer.php`, `phpmyadmin/`, `admin/`,
  `.htaccess`, `.user.ini`, `index.php.bak`, `index.php~`, `*.swp`, `.DS_Store`, `server-status`, `release/`, `docs/`,
  `app/core/db.php`, `bin/fncontrol-install.php` → **404 / 400** for all.
- Directory listing: `/assets/`, `/assets/vendor/`, `/assets/img/` → **403** (autoindex off). VERIFIED.
- `/api/v1/` → 401 problem+json (expected, no token).
- `phpinfo(` occurs nowhere in `app/ public/ bin/` (`06-permissions-secrets.txt`). VERIFIED.
- `X-Powered-By`: not sent (harness `expose_php = Off`, `/etc/php/8.3/fpm/php.ini:410`). Production php.ini NOT VERIFIED.
- `Server: nginx/1.24.0 (Ubuntu)` is disclosed: `server_tokens` is not set in `release/production/nginx-example.conf`
  and is commented out in the distro `nginx.conf:21`. Production sits behind Cloudflare (header replaced by `cloudflare`
  per project notes, NOT VERIFIED). **EXP-01 LOW**.
- nginx defence in depth: `nginx-example.conf:36-37` denies `env|ini|log|sql|md|csv|zip|bak|gz|key|pem`, `:42-43` denies dotfiles.
- Duplicate `X-Content-Type-Options: nosniff` header (PHP `app/core/bootstrap.php:49` + nginx `nginx-example.conf:58`), seen in
  `07-db-down.txt`. Harmless. INFO.

## 6.3 Hard-coded credentials / keys

| Finding | Location | Assessment |
|---|---|---|
| Ed25519 **public** keys (licence `L1`, update `U1`) | `app/core/product.php` (`product_license_public_keys`, `product_update_public_keys`) | Public keys, intended. Not a secret. |
| Fixed licence/update URLs `https://licence.fnsolutions.online/api/{check,update-download}.php` | `app/core/product.php` | Intended (documented "Fixed on purpose"). |
| `'admin_password' => 'Integration-Test-Pass-1'` (10 hits) | `tests/*mariadb*_test.php` | Test-only fixture used against a throw-away CI database. gitleaks default rules flag it; repo allowlist suppresses it (`02e-gitleaks.txt`). Not in the runtime code. INFO. |
| `otpauth://…secret=` / `'fnc_live_' . $secret` | `app/views/password.php:23`, `app/core/api.php:75` | Runtime-generated values, not literals. Not a finding. |
| Git history (242 commits) | gitleaks 8.30.0 | 0 leaks with repo config; 10 findings with default rules, all the test fixture above (`02e-gitleaks.txt`). VERIFIED. |

## 6.4 File permissions and writable directories (harness)

From `06-permissions-secrets.txt` (harness extraction from `git archive`, umask 022, chown to the PHP-FPM user `fnctrl`):

- World-writable code files: **0**. VERIFIED.
- Group-writable code files: 569 (the archive's 664/775 modes). Only matters if another account shares the group. LOW.
- **EXP-02 MEDIUM — code tree writable by the PHP-FPM user**: 249 files in `app/ public/ bin/` are writable by `fnctrl`,
  the same user that executes PHP. Required by the in-app self-update (already reported as SEC-02 in the 2026-12-09
  audit). Consequence: any future RCE/file-write bug becomes persistent code modification; the integrity screen only
  compares against a baseline written by the same user (project note `prod-integrity-audit`). Production ownership NOT VERIFIED.
- `storage/logs` 775, `storage/shipment-files` 775: group-writable runtime dirs. LOW.
- `storage/secrets` 700, `storage/backups`, `migrations`, `updates`, `uploads`, `verification` 750. VERIFIED (harness).
- Production modes: the customer guide prescribes site dir 751, public 755/644 (`release/production/FNCTRL_INSTALLATION_GUIDE.md`,
  project note). Production values NOT VERIFIED.

## 6.5 Findings

| ID | Severity | Finding | Evidence |
|---|---|---|---|
| EXP-02 | MEDIUM | PHP-FPM user can rewrite application code (self-update design). | `06-permissions-secrets.txt` |
| EXP-01 | LOW | nginx version disclosed; `server_tokens off` absent from shipped nginx example. | `06-http-exposure.txt` |
| EXP-03 | LOW | Group-writable code (569 files) and runtime dirs 775 from archive modes. | `06-permissions-secrets.txt` |
| EXP-04 | INFO | Test-only password literal in `tests/*mariadb*_test.php`. | `02e-gitleaks.txt` |

Every "OK" above is challenged in `10-refutacao.md` (section 6).

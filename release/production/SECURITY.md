# fnControl 1.7.1 — security

This document lists the controls in the code, the configuration the owner must check, and the risks that remain.
It was written from the code as it is in 1.7.1 (incident-remediation candidate, 2026-11-23/24 — base 1.7.0 plus
the A-01, A-04, A-05, A-09 through A-12 fixes below). Each control below was read in the source; where a control
depends on a database or a server setting that could not be run here, it says so.

## 1. Controls in the code

| Area | Control | Where |
|---|---|---|
| SQL | PDO prepared statements, `ATTR_EMULATE_PREPARES=false`, exceptions on error. Dynamic `WHERE` fragments are built only from fixed strings. | `app/core/db.php`, `app/views/search.php`, `app/core/auth.php` |
| Output encoding | `h()` / `e()` on output, Content-Security-Policy without `script-src 'unsafe-inline'`. | `app/core/helpers.php`, `app/core/bootstrap.php` |
| CSRF | Every POST route checks a per-session token with `hash_equals`. Logout is POST-only. | `csrf_check()` in `app/core/helpers.php`; 17 POST handler files |
| Sessions | Name `__Host-fnc`, `Secure`, `HttpOnly`, `SameSite=Lax`, strict mode, `session_regenerate_id` at login and after the second factor. Idle timeout (5–480 min) and absolute timeout (1–24 h). Sessions are listed in `user_sessions` and can be revoked by a global version. | `app/core/bootstrap.php`, `app/core/auth.php` |
| Passwords | `password_hash` / `password_verify` (PASSWORD_DEFAULT). Timing-equal dummy hash for unknown users. | `app/core/auth.php` |
| Login throttling | Per IP+login: 5 failures in 15 min blocks 15 min. Per IP: 20 failures in 15 min. Per login: delay after 30 failures (see F-09). Failures logged. | `app/core/auth.php` |
| Two-step login | TOTP (RFC 6238) for users who enabled it. Admins are required to enable it when the server can store secrets. Trusted-device cookie for 30 days. Replay protection with `totp_last_step`. | `app/core/totp.php` |
| TOTP secrets | Encrypted with libsodium `secretbox`. Key 32 random bytes in `storage/secrets/totp.key` (mode 0600). Symlinks refused. | `app/core/totp.php` |
| Authorisation | Server-side `can()` and `require_perm()` on every page and endpoint. Per-user and per-role permissions with dependencies. Licence can only remove permissions. | `app/core/auth.php` |
| Client IP | `CF-Connecting-IP` is trusted only from listed proxies (`trusted_proxies`). | `app/core/helpers.php` |
| Update packages | Ed25519 signature of the manifest (product key), SHA-256 of every file, path checks (`update_safe_path`), file-level backups, verified copies. | `app/core/system_updates.php`, `app/core/product.php` |
| Uploaded files | Logos and update ZIPs go to `storage/`, outside the document root. Image serving checks the name against a whitelist regex and checks the MIME type with `finfo`. | `public/image.php`, `app/views/page-setup.php`, `app/views/settings.php` |
| Storage | `storage/` is outside `public/`. `public/.htaccess` denies `.env`, `.ini`, `.log`, `.sql`, `.md`, `.csv`, `.zip`. | `public/.htaccess`, `docs/nginx-security-notes.md` |
| Error display | Off by default since 1.6.1 (F-04), set independently on every entry point including `public/image.php` (A-11). Any uncaught error or fatal now ends in a generic 503 — never a stack trace or PHP's blank error page — with exception detail shown only when `app.debug` is explicitly on (A-04). | `app/core/bootstrap.php`, `app/core/error_handling.php`, `public/image.php` |
| Database outage | A database failure anywhere (not only session checks) ends in a clean, translated 503 with `Retry-After`, never a leaked exception. | `app/core/error_handling.php` |
| Migrations | Pre-analysis of all pending SQL before any runs. Refuses `DELIMITER`, `BEGIN … END`, transaction control, `LOAD DATA`, `INTO OUTFILE`, and result-set statements. Named lock (F-02). Checksum per file. | `app/core/migrations.php`, `app/core/sql_statements.php` |
| Audit trail | `history` table with triggers blocking UPDATE and DELETE. IP addresses are truncated (IPv4 /24, IPv6 /64) at write time, not scrubbed later by an UPDATE — the old 90-day cleanup silently failed against these same triggers (F-01, fixed). | `sql/schema.sql`, `app/core/helpers.php` |
| Headers | CSP (enforced by default), `Permissions-Policy`, `Cross-Origin-Opener-Policy: same-origin`, `X-Robots-Tag`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`. HSTS is sent by the web server (primary) and, as a second layer, by PHP itself whenever the request arrived over HTTPS (A-10). | `app/core/bootstrap.php` |
| Licence-check failure | Blocks immediately (readonly, all licensed features off) on any licence-check failure other than a fresh/pre-migration install — previously this fell back to full access on any error (A-09). | `app/core/license.php` |
| Update extension preflight | The update engine refuses to touch any file until it has confirmed every PHP extension fnControl needs is loaded, with a clear message — previously a missing extension only surfaced as an opaque fatal error mid-update (A-12). | `app/core/system_updates.php` |

## 2. What the owner must configure

- [ ] HTTPS on the public site, with a valid certificate. The session cookie is `Secure`; without HTTPS nobody can log in.
- [ ] `Strict-Transport-Security: max-age=31536000` on the HTTPS vhost (see `nginx-example.conf`). Since 1.7.1 PHP
      also sends it as a second layer whenever the request arrived over HTTPS, but the vhost header is still the
      primary control. Add `includeSubDomains` only after checking every subdomain serves HTTPS.
- [ ] Document root is `public/`. `config.php`, `app/`, `storage/`, `sql/` and `lang/` are not web-reachable.
- [ ] `config.php` is mode 0640, owned by the site user, and not in any backup that goes to a shared location.
- [ ] `display_errors` is Off in the PHP pool, and `app.debug` is not set in `config.php`.
- [ ] `storage/secrets/` is mode 0700. `totp.key` is mode 0600.
- [ ] Database user has privileges on its own schema only. No `SUPER`, no `FILE`, no global `GRANT`.
- [ ] Every admin has TOTP set up and a password of 16+ characters from a password manager (F-09).
- [ ] `trusted_proxies` lists only your own reverse proxies (default `127.0.0.1,::1,10.97.0.1`). Check that default against your network.
- [ ] Set `session_idle_minutes` and `session_max_hours` in Settings to the values your policy requires.
- [ ] Cron jobs are installed (`INSTALL.md` section 7).
- [ ] Off-site backups are encrypted, and the TOTP key is stored apart from the database dumps (F-08).

## 3. Secrets and backups

- Database password: only in `config.php`. The installer never accepts it as a command-line option.
- App secret (QR signing): generated at first use and stored in the `settings` table; it can also be set in
  `config.php` (`app.app_secret`, at least 32 characters).
- TOTP key: `storage/secrets/totp.key`. Losing it makes every stored 2FA secret unreadable. Keep an offline copy.
- Backups under `storage/backups/` contain the full database, including password hashes and encrypted 2FA secrets.
  Treat them as confidential and delete old ones.
- Update packages: the signing key is held by the supplier and is never on the server or in the repository.
- The repository contains no credentials. Check with `git grep` before any release (CI does a package check).

## 4. Known risks that remain

| ID | Risk | Mitigation until fixed |
|---|---|---|
| F-07 | Admin 2FA is silently not enforced if the TOTP key or sodium is unavailable (a deliberate trade-off: this avoids locking out every admin if the extension goes missing). An "admin 2FA unavailable" warning is shown to the admin when this happens — it is not silent to them, only to anyone not reading the warning. | Check the "admin 2FA unavailable" warning after every change. |
| F-08 | The TOTP key and the database can be lost or copied together. | Separate backups, as in section 3. |
| F-09 | Password policy is 10+ characters with letters and digits. Login throttling per account is light. | TOTP for every user. Long, unique passwords. |
| F-10 | Production depends on the supplier's licence server. Since 1.7.1 a licence-check failure (not just an expired/invalid licence) blocks access immediately instead of falling back to full access (A-09) — this removes the "silent full access on error" failure mode, but the external dependency itself remains. | Confirm grace period and offline behaviour with the supplier before go-live. |
| F-14 | `style-src 'unsafe-inline'` in the CSP. | Accepted for now. |

**Fixed since 1.6.1:**
- F-01 (IP addresses in `history` not removed after 90 days): fixed in 1.7.1 by truncating the IP at write time
  instead of trying to scrub it later with an `UPDATE`, which silently failed against the append-only triggers.
  There is no longer anything to disclose beyond "IP addresses are stored truncated to /24 (IPv4) or /64 (IPv6)".
- F-06 (a database failure during session check let a revoked session through): fixed in 1.7.1. A real database
  failure during the session-revocation check is now treated as unverifiable and the request is refused (503),
  rather than treated as "session is fine". Only the one case of a not-yet-migrated `user_sessions` table still
  lets the request through, same as before.

## 5. Reporting a problem

Report suspected vulnerabilities to the supplier. Do not post exploit details in tickets, chat, or the repository.
Include the version (1.7.1), what you did, and what you saw. Do not include real customer data.

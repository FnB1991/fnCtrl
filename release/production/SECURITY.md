# fnControl 1.6.1 — security

This document lists the controls in the code, the configuration the owner must check, and the risks that remain.
It was written from the code as it is in 1.6.1. Each control below was read in the source; where a control depends on
a database or a server setting that could not be run here, it says so.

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
| Error display | Off by default in 1.6.1 (F-04). | `app/core/bootstrap.php` |
| Migrations | Pre-analysis of all pending SQL before any runs. Refuses `DELIMITER`, `BEGIN … END`, transaction control, `LOAD DATA`, `INTO OUTFILE`, and result-set statements. Named lock (F-02). Checksum per file. | `app/core/migrations.php`, `app/core/sql_statements.php` |
| Audit trail | `history` table with triggers blocking UPDATE and DELETE (see F-01 for the IP-removal conflict). | `sql/schema.sql` |
| Headers | CSP (enforced by default), `Permissions-Policy`, `Cross-Origin-Opener-Policy: same-origin`, `X-Robots-Tag`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`. HSTS from the web server. | `app/core/bootstrap.php` |

## 2. What the owner must configure

- [ ] HTTPS on the public site, with a valid certificate. The session cookie is `Secure`; without HTTPS nobody can log in.
- [ ] `Strict-Transport-Security: max-age=31536000` on the HTTPS vhost only (see `nginx-example.conf`). Add
      `includeSubDomains` only after checking every subdomain serves HTTPS.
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

## 4. Known risks that remain (see PRODUCTION_AUDIT_v1.6.1.md)

| ID | Risk | Mitigation until fixed |
|---|---|---|
| F-01 | IP addresses in `history` are not removed after 90 days (trigger conflict). | Owner decides the approach. Until then, IP addresses stay in the audit trail. Disclose this in your privacy notice. |
| F-06 | A database failure during session check lets a revoked session through. | Keep the database available. Revoke sessions only after confirming the database is up. |
| F-07 | Admin 2FA is silently not enforced if the TOTP key or sodium is unavailable. | Check the "admin 2FA unavailable" warning after every change. |
| F-08 | The TOTP key and the database can be lost or copied together. | Separate backups, as in section 3. |
| F-09 | Password policy is 10+ characters with letters and digits. Login throttling per account is light. | TOTP for every user. Long, unique passwords. |
| F-10 | Production depends on the supplier's licence server. | Confirm grace period and offline behaviour with the supplier before go-live. |
| F-14 | `style-src 'unsafe-inline'` in the CSP. | Accepted for now. |

## 5. Reporting a problem

Report suspected vulnerabilities to the supplier. Do not post exploit details in tickets, chat, or the repository.
Include the version (1.6.1), what you did, and what you saw. Do not include real customer data.

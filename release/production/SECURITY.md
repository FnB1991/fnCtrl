# fnCtrl — security

Applies to the current release (2.13.1 at the time of writing; the version is in the `VERSION` file). Later changes
to the controls are listed per release in `CHANGELOG.md`.

This document lists the controls in the code, the configuration the owner must check, and the risks that remain.
It was originally written from the code as it was in 1.7.1 (incident-remediation candidate, 2026-11-23/24 — base
1.7.0 plus the A-01, A-04, A-05, A-09 through A-12 fixes below), reviewed again at 1.7.3 (2026-11-25): the
1.7.2/1.7.3 changes were a reference-format parsing fix and two UI fixes, neither touching anything in this
document, so no control below changed — reviewed again at 1.8.0 (2026-11-25): the two 1.8.0 changes are a
dark-mode toggle (purely client-side, `localStorage`-only, loaded as an external script with no inline script and
no change to the CSP `script-src`/`style-src` policy below) and a shipment-creation idempotency fix (a new,
additive-only database table plus a server-side atomic claim/replay check; a data-integrity fix for a
double-submission bug, not a security control, per `CHANGELOG.md`) — reviewed again at 1.9.0/2.0.0/2.1.0: the new
Analytics module (1.9.0) is gated the same way as every other licensed module (`license_perm_allowed()` ahead of
any role/permission check, see "Authorisation" below) and adds no new kind of control; 2.0.0 is a navigation/layout
redesign with, by its own release notes, no new permissions and no database migrations; 2.1.0 only changes which
already-authenticated admins can see which "What's new" items, a display-layer filter with no effect on any
control below — none of the three changed anything in this document — reviewed again at 2.1.1 (2026-11-28): fixes
SEC-01, a real throttle-bypass bug in the login flow (see "Fixed since 1.6.1" below for exactly what changed and
what did not) — reviewed again at 2.1.2 (2026-11-29): a CSS fix (`.carrier-address{display:block}` in
`public/assets/app.css`) and a lang-string fix (the Analytics "By status" footnote, `lang/{en,pt,nl}.php` and
`app/views/reports.php`) found in a post-release UI/UX audit; neither touches any control, any output-encoding
path, or any data this document covers — no control below changed — reviewed again at 2.1.3 (2026-12-01): the
pallet-scan parser (`pallet_scan_parse()`, `app/core/scanning.php`) now also accepts hyphens in the shipment-number
part of a pallet code; the HMAC token check for camera scans, the existing-pallet lookup and the wrong-shipment check
are unchanged, so no scan control is weakened. The other two changes (demo-installer `cmr_date`, visible product name)
touch no control — reviewed again at 2.2.0 (2026-12-01): optional planned transport fields on the shipment
(migration 027, four NULL-able `shipments` columns) and a server-set CMR date. The new inputs go through the same
CSRF-checked New CMR / correction form, the same `shipments.create` / `shipments.correct` permissions and the same
prepared statements as the existing fields; every output uses `h()` (views) or `textContent` (Outbound auto-refresh).
The search adds `LIKE ?` terms with bound values only. The driver name is personal data, kept with the shipment
record under its existing retention; it is not printed. No control below changed. Each control below was read in the source;
where a control depends on a database or a server setting that could not be
run here, it says so.

## 1. Controls in the code

| Area | Control | Where |
|---|---|---|
| SQL | PDO prepared statements, `ATTR_EMULATE_PREPARES=false`, exceptions on error. Dynamic `WHERE` fragments are built only from fixed strings. | `app/core/db.php`, `app/views/search.php`, `app/core/auth.php` |
| Output encoding | `h()` / `e()` on output, Content-Security-Policy without `script-src 'unsafe-inline'` or (since 1.7.1) `style-src 'unsafe-inline'` — `style-src` uses `'self'` plus a per-request nonce instead (F-14). | `app/core/helpers.php`, `app/core/bootstrap.php` |
| CSRF | Since 2.6.0 every POST through the front controller is checked once centrally, before any endpoint or view runs (SEC-01); each POST handler keeps its own check as a second line. Per-session token compared with `hash_equals`, rotated with the session id after the second factor (SEC-02). Logout is POST-only. | `public/index.php`, `csrf_check()` in `app/core/helpers.php`, POST handler files; `tests/front_controller_behaviour_test.php` |
| Sessions | Name `__Host-fnc`, `Secure`, `HttpOnly`, `SameSite=Lax`, strict mode, `session_regenerate_id` at login and after the second factor. Idle timeout (5–480 min) and absolute timeout (1–24 h). Sessions are listed in `user_sessions` and can be revoked by a global version. | `app/core/bootstrap.php`, `app/core/auth.php` |
| Passwords | `password_hash` / `password_verify` (PASSWORD_DEFAULT). Timing-equal dummy hash for unknown users. 10+ characters, letters and digits required, and (since 1.7.1) a common-weak-password blocklist checked after folding case/separators/leetspeak. | `app/core/auth.php`, `app/core/helpers.php` |
| Login throttling | Per IP+login: 5 failures in 15 min blocks 15 min. Per IP: 20 failures in 15 min. Per login: delay after 30 failures. Per account across any source IP (since 1.7.1): hard 15-min block after 50 failures in 15 min, closing the distributed-credential-stuffing gap described under F-09. Failures logged. Since 2.1.1 (SEC-01), the per-IP+login failure counter is cleared only after a complete sign-in — password, and a valid second-factor code when 2FA is enabled — not after the password step alone, so a correct password no longer resets the throttle while 2FA guessing continues. | `app/core/auth.php` |
| Two-step login | TOTP (RFC 6238) for users who enabled it. Admins are required to enable it when the server can store secrets. Trusted-device cookie for 30 days. Replay protection with `totp_last_step`. | `app/core/totp.php` |
| TOTP secrets | Encrypted with libsodium `secretbox`. Key 32 random bytes in `storage/secrets/totp.key` (mode 0600). Symlinks refused. | `app/core/totp.php` |
| Authorisation | Server-side `can()` and `require_perm()` on every page and endpoint. Per-user and per-role permissions with dependencies. Licence can only remove permissions. | `app/core/auth.php` |
| Client IP | `CF-Connecting-IP` is used only when "Behind Cloudflare" is ticked and the connection comes from a listed proxy (`trusted_proxies`). Since 2.11.0 the list takes exact addresses and IPv4/IPv6 ranges in CIDR notation (at least /8 for IPv4, /16 for IPv6; invalid entries refuse the save), and `X-Forwarded-Proto: https` is believed by the API only from a listed proxy. No provider is assumed. System › Integrity shows the connection address, whether it is a trusted proxy and the detected client address. | `app/core/helpers.php`, `app/core/api.php`, `app/actions/settings.php`; `tests/client_ip_test.php`, `tests/v2110_api_mariadb_test.php` |
| Integration API tokens | Bearer token stored as SHA-256 only, HTTPS only, 60 requests per minute per token, per-token `Idempotency-Key`. Since 2.11.0 a new token is isolated to the orders it sent (`shipments:own`); reading every token's orders needs the explicit scope `shipments:read-all`, and cancelling stays limited to the token's own orders. Tokens created before 2.11.0 keep full access until replaced. Another token's order answers exactly like a missing one (404). | `app/core/api.php`, `docs/API.md`; `tests/v2110_api_mariadb_test.php` |
| Licence and the API (2.11.2) | The REST API follows the licence like the web interface: a blocked licence answers every call with `403 licence_blocked`; a read-only licence refuses writes with `403 licence_read_only` while reads keep working. Before 2.11.2 the API kept accepting orders under a blocked licence (LIC-01). | `api_license_gate()` in `app/core/api.php`; `tests/v2112_release_readiness_test.php` |
| Webhook requests (SSRF) | Since 2.11.0 the receiver's host name is resolved once (A and AAAA); every address must be public (private, loopback, link-local, CGNAT, documentation, benchmark, multicast, reserved, IPv4-mapped/compatible IPv6, NAT64, 6to4 and Teredo are refused), and the request is pinned to the checked address with the host name kept for SNI and certificate verification; no proxy, no redirects. The same rules apply without cURL. | `webhook_ip_is_public()`, `webhook_target()`, `webhook_send_pinned()` in `app/core/api.php`; `tests/v2110_webhook_ssrf_test.php` |
| Outgoing e-mail (SMTP) | Certificates always verified. Since 2.11.0 AUTH is only sent over STARTTLS or SSL/TLS: Email settings refuse a user name with encryption "none", delivery refuses such a configuration before connecting, and System health shows it red. | `app/core/mailer.php`, `app/views/system-health.php`; `tests/v2110_mail_auth_test.php` |
| Password reset requests | "Forgot password?" answers the same text for every name. Since 2.11.0 every request counts towards 10 per IP address per hour (stored in `login_attempts` under the marker `:password-reset` with `success=1`, so the sign-in throttle is not affected), 3 links per account per hour, and the e-mail is sent after the answer (`fastcgi_finish_request()` / `litespeed_finish_request()`), so the answer time does not reveal whether the account exists. With mod_php or the built-in server the e-mail is still sent before the answer. | `app/core/password_links.php`, `fn_after_response()` in `app/core/helpers.php`; `tests/v2110_security_mariadb_test.php` |
| Proof of delivery and loading photos | The public POD page needs a signed link token; since 2.11.0 it accepts at most 20 posts per IP per hour (counted in `login_attempts` under `:pod` with `success=1`, then `429`), and the IP stored with a record is truncated like History IPs. Loading photos are removed after 365 days, POD records after 2 years: row first, then the file, only for relative paths that resolve inside `storage/shipment-files` and are regular files (never a link), never during maintenance; a file that cannot be deleted is logged and later quarantined by the orphan sweep. | `app/core/pod.php`, `public/pod.php`, `app/core/shipment_files.php`; `tests/v2110_security_mariadb_test.php` |
| Update packages | Ed25519 signature of the manifest (product key), SHA-256 of every file, path checks (`update_safe_path`), file-level backups, verified copies. | `app/core/system_updates.php`, `app/core/product.php` |
| Offered updates (2.7.0) | The offer comes only inside the signed licence answer (key L1, nonce, time) and is kept only for the running version. The download URL is fixed in `product.php` (HTTPS, certificate checked, no redirects, 64 MB limit, new file name, never overwrites). The file must match the offered SHA-256 and then passes the same signature and manifest checks as an upload; it is applied only after the admin's password and confirmation. The download proves the licence with the same installation hash as the licence check; fnAdmin re-checks the licence and the "includes updates" switch on every download. | `app/core/update_online.php`, `app/core/license_online.php`; `tests/v270_contract_test.php` |
| Uploaded files | Logos and update ZIPs go to `storage/`, outside the document root. Image serving checks the name against a whitelist regex and checks the MIME type with `finfo`. | `public/image.php`, `app/views/page-setup.php`, `app/views/settings.php` |
| Storage | `storage/` is outside `public/`. `public/.htaccess` denies `.env`, `.ini`, `.log`, `.sql`, `.md`, `.csv`, `.zip`. | `public/.htaccess`, `docs/nginx-security-notes.md` |
| Error display | Off by default since 1.6.1 (F-04), set independently on every entry point including `public/image.php` (A-11). Any uncaught error or fatal now ends in a generic 503 — never a stack trace or PHP's blank error page — with exception detail shown only when `app.debug` is explicitly on (A-04). | `app/core/bootstrap.php`, `app/core/error_handling.php`, `public/image.php` |
| Database outage | A database failure anywhere (not only session checks) ends in a clean, translated 503 with `Retry-After`, never a leaked exception. | `app/core/error_handling.php` |
| Named locks | Since 2.6.0 lock names carry the database name (`<schema>.<name>`, a hash when longer than 64 characters), so one installation cannot block another on a shared MariaDB server (DB-01). A lock that cannot be obtained refuses the operation; only obtained locks are released. | `app/core/locks.php`; `tests/mariadb_integration_test.php` |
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
- [ ] `trusted_proxies` lists only your own reverse proxies (default `127.0.0.1,::1,10.97.0.1`). Check that default against your network. Since 2.11.0 a range can be given in CIDR notation (for example a proxy provider's published ranges); list only ranges whose every address is a proxy you rely on.
- [ ] Set `session_idle_minutes` and `session_max_hours` in Settings to the values your policy requires.
- [ ] Cron jobs are installed (`INSTALL.md` section 7).
- [ ] Off-site backups are encrypted, and the TOTP key is stored apart from the database dumps (F-08).

## 3. Secrets and backups

- Database password: only in `config.php`. The installer never accepts it as a command-line option.
- App secret (QR signing): generated at first use and stored in the `settings` table; it can also be set in
  `config.php` (`app.app_secret`, at least 32 characters).
- TOTP key: `storage/secrets/totp.key`. Losing it makes every stored 2FA secret unreadable. Keep an offline copy.
- Backups under `storage/backups/` contain the full database, including password hashes and encrypted 2FA secrets.
  Treat them as confidential and delete old ones. Since 2.10.0 the daily backup also writes a files archive (photos,
  signatures, documents). The 2FA key is put in that archive **only when the backup set is encrypted** with the
  backup public key, so key and dump are never together in plain text; without encryption, and when users use 2FA,
  System health warns that the key is not backed up. Restore is command-line only (`bin/fncontrol-restore.php`) and the server never decrypts
  a backup: the private key stays offline.
- **F-08 in practice:** `storage/secrets/totp.key` and `storage/backups/*.sql.gz` sit under the same `storage/`
  tree. A backup job that simply archives the whole site directory (or the whole of `storage/`) into one tarball
  puts the key and the data it unlocks in the same place — whoever gets that tarball gets both. Point your
  off-site backup job at the two separately instead of archiving `storage/` as a unit:
    ```
    # database dump(s) -> one destination
    rsync storage/backups/ user@backup-host:/path/db-backups/
    # TOTP key -> a different destination (and ideally a different off-site account/provider)
    rsync storage/secrets/totp.key user@backup-host-2:/path/key-backup/
    ```
  Encrypt both legs, but especially the key leg — it is small, rarely changes, and is the one piece that, combined
  with a database dump, decrypts every user's 2FA secret.
- Update packages: the signing key is held by the supplier and is never on the server or in the repository.
- The repository contains no credentials. Check with `git grep` before any release (CI does a package check).

**Reviewed again at 2.6.0 (2026-12-07, engineering audit of 2.4.1/2.5.0):**
- SEC-01 central CSRF check and SEC-02 token rotation after the second factor: see section 1.
- SEC-03: page-setup values are range-checked server-side (`page_setup_cmr_values()`).
- SEC-04: customer search escapes LIKE wildcards with `ESCAPE '!'` and is limited to 100 characters
  (`sql_like_contains()`); the 2.5.0 endpoints `api-customer-match` and `api-customer-verify` are POST-only with CSRF,
  need `shipments.create`, `shipments.correct` or `customers.edit`, and cap every field at 190 characters (checked by `tests/front_controller_behaviour_test.php`). Other
  search pages (search, carriers) still pass `%`/`_` through as wildcards: within the caller's own permission, a wider search only.
- SEC-05 (accepted, decision): `app_secret`, the HMAC key of pallet-label tokens, stays in the `settings` table.
  Anyone with database read access could forge a label token; label tokens only prove that a printed label was
  produced by this installation and grant no access. Backups are encrypted. Moving the secret to `storage/secrets`
  would need a migration and a coordinated key change on every printed label; not done.
- SEC-06 (accepted, by design): `public/image.php` serves logos and the CMR background from `storage/uploads` without
  a session, with a name whitelist, `finfo` MIME check, and `Content-Security-Policy: sandbox` for SVG.
- DB-02: `history` stays append-only (triggers); nothing in the application deletes it.

**Release-readiness review of 2.6.0 (2026-12-07):**
- SEC-05 reassessed, still accepted: the scan endpoints accept a pallet code with or without its token
  (`app/core/scanning.php`, the token is checked only when present), and every scan needs a signed-in user with the
  loading permission. A forged token therefore gives nothing that typing the pallet code does not already give. Risk
  stays low; moving the key remains a later, coordinated change.
- SEC-06 reassessed, still accepted: `image.php` serves only whitelisted names of the logo/background uploads, with
  `X-Content-Type-Options: nosniff` and a sandbox CSP for SVG. No other file in `storage/` is reachable through it.
- Static analysis in CI, blocking: Semgrep `p/php` + `p/javascript` + project rules `.semgrep/fnctrl.yml`
  (request data echoed without `h()`, request data concatenated into SQL text, `include`/`require` built from request
  data; rule tests in `.semgrep/fnctrl.php`). Five registry rules are excluded because they flag every value that
  passes through a variable, including escaped output and bound parameters (`echoed-request`, `tainted-sql-string`,
  `tainted-callable`, `tainted-filename`, `react-unsanitized-method` on vanilla JS); the project rules cover the same
  sinks with fnCtrl's sanitizers (`h()`, `(int)`, the route whitelist). Every remaining registry finding was read:
  three led to hardening (carriers CSV import builds its SQL from a fixed column list; shipment detail casts the
  pallet position; `login.php` maps the language through `lang_code()` before including a language file), none was
  exploitable.
- Secret scanning in CI, blocking: gitleaks 8.30.0 (binary pinned by SHA-256) over the working tree and the full git
  history. `.gitleaks.toml` allows only values containing "test" in files under `tests/` (the throw-away MariaDB
  test password). No real credential was found.
- PHPStan level 8 (clean) catches unchecked `false`/`null` returns, which removed several silent error paths
  (`hash_file()`, `file()`, `gzcompress()`, `unpack()` failures).
- The visual/accessibility review found no security-relevant issue.

## 4. Known risks that remain

| ID | Risk | Mitigation until fixed |
|---|---|---|
| F-07 | Admin 2FA is silently not enforced if the TOTP key or sodium is unavailable (a deliberate trade-off: this avoids locking out every admin if the extension goes missing). An "admin 2FA unavailable" warning is shown to the admin when this happens — it is not silent to them, only to anyone not reading the warning. As of 1.7.1, this condition is also written to the server error log (throttled to at most once an hour) so it surfaces in monitoring/alerting even when no admin happens to be looking at an admin screen at the time. | Check the "admin 2FA unavailable" warning after every change, and watch the server log for `[fnControl][security] admin 2FA is required by policy but cannot be enforced`. |
| F-08 | The TOTP key and the database can be lost or copied together. | Separate backups, as in section 3. |
| F-10 | Production depends on the supplier's licence server — but this is already tolerant of that server being down, not just of the installation's own database being down (which A-09 covers). The installed licence itself is a locally-stored, Ed25519-signed text (`license_text`), checked entirely offline against the embedded public key — no network call is needed to know the licence is valid at all. The *online* check (`license_online_check()`, against the supplier's server) only looks for a revocation/suspension and is purely additive: its last good answer is cached locally, and if the supplier's server cannot be reached, the installation keeps running on that cached answer for `FN_LICENSE_ONLINE_WARN_DAYS` (3) days silently, then shows a warning, and only actually blocks after `FN_LICENSE_ONLINE_BLOCK_DAYS` (7) days with no successful contact — see `tests/v150_license_online_test.php`. A-09's fail-closed change (blocking on a *local* DB error) is unrelated and does not shorten this grace period. | Since 2.11.0 administrators are e-mailed on day 3 and day 6 without contact (when e-mail is set up); `INSTALL.md` § 9 describes the offline period. Confirm 7 days is enough grace for your situation; the two constants in `app/core/license_online.php` can be raised if you want more slack before the supplier's server being down becomes a block. |

**Fixed since 1.6.1:**
- F-01 (IP addresses in `history` not removed after 90 days): fixed in 1.7.1 by truncating the IP at write time
  instead of trying to scrub it later with an `UPDATE`, which silently failed against the append-only triggers.
  There is no longer anything to disclose beyond "IP addresses are stored truncated to /24 (IPv4) or /64 (IPv6)".
- F-06 (a database failure during session check let a revoked session through): fixed in 1.7.1. A real database
  failure during the session-revocation check is now treated as unverifiable and the request is refused (503),
  rather than treated as "session is fine". Only the one case of a not-yet-migrated `user_sessions` table still
  lets the request through, same as before.
- F-09 (password policy and account-level login throttling were both light): fixed in 1.7.1. `password_problem()`
  now also rejects common weak passwords (a blocklist checked after folding case, separators, and basic leetspeak
  substitutions, so `P@ssw0rd_123` is caught as a variant of `password123`), on top of the existing 10+
  characters / letters+digits rule. Separately, `attempt_login()` now hard-blocks an account for 15 minutes once
  it sees 50 failed attempts in 15 minutes *from any mix of source IPs*, closing the gap where a distributed
  credential-stuffing attack against one account — spread across many IPs so no single IP ever tripped the
  existing per-IP (20) or per-IP+login (5) blocks — was only ever slowed by a soft delay capped at 5 seconds. See
  `tests/v170_password_policy_test.php` and `tests/v170_login_bruteforce_test.php`.
- F-14 (`style-src 'unsafe-inline'` in the CSP): fixed in 1.7.1. Every inline `style="..."` attribute in the app
  has been converted to either a CSS class in `app.css`, the native `hidden` attribute (for the one show/hide
  toggle that used `style="display:none"`), or, for the one genuinely per-request/dynamic case (the CMR label
  preview's field positions), a `<style>` block carrying the existing per-request CSP nonce. `style-src` now reads
  `'self' 'nonce-<random>'` with no `'unsafe-inline'`. See `tests/pl7_static_test.php`.
- SEC-01 (the two-factor login throttle could be reset by the attacker): fixed in 2.1.1. `attempt_login()` cleared
  the `login_attempts` failure counter right after password verification succeeded, even while the second factor
  was still pending. Wrong TOTP codes are recorded in that same table, so someone who already had the password
  could repeatedly clear the counter by re-submitting it between guesses, so the 5-failures/15-minute lockout
  never actually triggered against a sustained TOTP-guessing attempt. The counter is now cleared only after a
  COMPLETE sign-in (password, and a valid second-factor code when 2FA is enabled), via a new
  `login_failures_clear()` helper called from `attempt_login()`'s trusted-device and no-2FA branches and from
  `totp_verify_pending_login()` in `app/core/totp.php`. This only restores the intended throttle on the sign-in
  flow itself; it does not change the per-IP, per-login, or per-account throttle thresholds described above (F-09),
  and it does not add a new control — it fixes a gap in an existing one. See `tests/totp_login_flow_test.php`.

## 5. Reporting a problem

Report suspected vulnerabilities to the supplier. Do not post exploit details in tickets, chat, or the repository.
Include the version (page footer or `VERSION` file), what you did, and what you saw. Do not include real customer data.

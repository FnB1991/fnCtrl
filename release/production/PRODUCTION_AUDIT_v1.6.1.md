# fnControl 1.6.1 — production readiness audit

Baseline: `main` at commit `242f6f2` (VERSION 1.6.0). Work branch: `release/production-readiness`.

This audit was done by reading the code, plus the test runner. The environment used for the audit had PHP 8.3 and
no MariaDB server, no Docker daemon, and no network access for package installs. Everything that needs a live
MariaDB 11.8 server is marked **unverified** below. Nothing in this document is marked "verified" unless it was run.

## Status legend
- **Fixed**: change made in this release, with a regression test that fails on 1.6.0 and passes on 1.6.1.
- **Open, documented**: not changed. It needs an owner decision, a live database, or a behaviour change that should not be made silently.

## Findings

| ID | Severity | Area / file | Finding | Status |
|---|---|---|---|---|
| F-01 | High | `sql/schema.sql:82-83`, `app/core/helpers.php:290-304` | The `history` table has a trigger `history_no_update` that raises an error on any UPDATE. `history_ip_cleanup()` runs `UPDATE history ...` to remove IP addresses after 90 days (the retention rule in PATCH_v1.2.7-pl22). The error is caught and ignored, so the cleanup never removes anything. The GDPR retention promise is not kept. The existing integration test calls the function against a fake PDO, so it does not see this. | **Open, owner decision.** The trigger body must be a `BEGIN … END` block, and the migration runner refuses compound statements (`sql_statements.php`). Options: (a) allow updates to `ip_address`/`details` only, in code with a compound trigger applied by hand under owner supervision; (b) drop the 90-day IP removal promise; (c) move history IP removal to a separate, documented DBA procedure. Not executed on MariaDB. |
| F-02 | Medium | `app/core/migrations.php` | The migration runner had no lock. Two runs at the same time (two admins, or the web and the CLI) could both read the same pending list and apply the same DDL twice. | **Fixed.** Named lock `GET_LOCK('fncontrol_migrations', 0)` held for the whole run, released in `finally`. Regression test `tests/v161_migration_lock_contract_test.php`. Concurrency behaviour itself is **unverified** on MariaDB. |
| F-03 | Medium | `app/core/bootstrap.php` | No `X-Content-Type-Options` or `Referrer-Policy` header. Document URLs carry shipment numbers. | **Fixed** for both headers (`nosniff`, `same-origin`). Test: `v161_security_headers_contract_test.php`. HSTS is not sent by the app; it must be sent only from the HTTPS vhost (see `nginx-example.conf`). |
| F-04 | Medium | `app/core/bootstrap.php` | The app did not control `display_errors`. In a server with a development `php.ini`, PHP errors and file paths would appear in the page. | **Fixed.** `display_errors=0` and `log_errors=1` by default. `app.debug => true` in config is the only way to turn display back on. Test: `v161_production_error_display_contract_test.php`. |
| F-05 | Medium | `app/core/install.php` | The installer preflight did not require `zip` (ZipArchive, needed for signed updates) or `fileinfo` (finfo, needed for uploaded images). An install could pass the checks and then fail on the first update or logo. | **Fixed.** Both added to `FN_INSTALL_EXTENSIONS`, with labels in en/pt/nl. Test: `v161_install_extensions_contract_test.php`. |
| F-06 | Medium | `app/core/auth.php` `enforce_session_registration()` | If the `user_sessions` query fails with a `PDOException`, the session-revocation check is skipped (fail open). A revoked session stays valid for as long as the database is failing. | **Open, documented.** Changing this to fail closed can lock everyone out during a database outage. Owner should decide. |
| F-07 | Medium | `app/core/auth.php` `admin_2fa_policy_active()`, `totp_storage_available()` | Admin 2FA is enforced only when the TOTP key can be read. If sodium is missing or `storage/secrets` is unusable, admin 2FA is silently not enforced. The code does this on purpose to avoid lock-out. | **Open, documented.** Monitor the "admin 2FA unavailable" warning after every deploy. |
| F-08 | Medium | `app/core/totp.php`, `storage/secrets/totp.key` | The TOTP encryption key lives on the same host as the database, and in the same storage tree as backups. A copy of the site folder plus the database dump can decrypt the 2FA secrets. | **Open, documented.** Back up `storage/secrets/totp.key` separately and store it apart from database dumps (see `SECURITY.md`). |
| F-09 | Medium | `app/core/helpers.php:347` `password_problem()`, `app/core/auth.php` `attempt_login()` | Password policy is 10+ characters with letters and digits. There is no breached-password check. Per-account throttling after 30 failures adds at most 5 seconds of delay, and it is shared across IPs. A distributed attack can still try many passwords per account. | **Open, documented.** Stronger policy is a behaviour change for users; owner should decide. Compensating control: use long passwords and keep 2FA on for every admin. |
| F-10 | Medium | `app/core/license_online.php`, `bin/fncontrol-license-check.php`, `app/core/product.php` | Production depends on an external licence server (`licence.fnsolutions.online`). A cron job checks every minute. A revoked, suspended, or unreachable installation is blocked. | **Open, documented.** This is a commercial control, not a defect. Continuity risk: confirm the grace period and the offline behaviour with the supplier before go-live. Not changed. |
| F-11 | Low | `sql/migrations/*.sql` | Migrations use MariaDB-only syntax (`ADD COLUMN IF NOT EXISTS`, `ADD UNIQUE KEY IF NOT EXISTS`, `CREATE TABLE IF NOT EXISTS`). MySQL 8 will reject them. | **Documented.** Supported engine: MariaDB 11.8 (the version named in the project's patch notes). MySQL is not supported. |
| F-12 | Low | `sql/migrations/*.sql` | DDL in MariaDB is not transactional. A migration that fails halfway leaves its partial changes in place. The runner records a version only after all its statements run, so a re-run may fail on objects that already exist. | **Documented.** The runner takes a gzip SQL backup before migrations (`storage/backups/`). Restore that backup, do not hand-edit (see `ROLLBACK.md`). |
| F-13 | Low | `app/core/bootstrap.php` | Settings reads for idle and absolute session limits swallow exceptions and fall back to defaults. | **Documented.** Defaults are safe (60 min idle, 12 h absolute). |
| F-14 | Info | `app/core/bootstrap.php` CSP | `style-src 'unsafe-inline'` is allowed. | **Documented.** Removing it needs a template-wide refactor. |
| F-15 | Info | repository | No CI workflow existed. | **Fixed.** `.github/workflows/ci.yml` runs lint, tests, and a forbidden-file check on the archive. **Unverified:** it has not run on GitHub Actions from this environment. |
| F-16 | Info | `composer.json` | The description said PHP 8.5; the code and `docs/SPEC.md` say PHP 8.3+. | **Fixed.** |

## Checks run in this environment

| Check | Command | Result |
|---|---|---|
| Baseline suite (1.6.0, before changes) | `php bin/run-tests.php` | lint 208/208, tests 124/124, RESULT: ALL OK |
| Suite after changes (1.6.1) | `php bin/run-tests.php` | lint 212/212, tests 128/128, RESULT: ALL OK |
| New tests fail on 1.6.0 | `git stash` of `migrations.php` and `bootstrap.php`, then run the two contract tests | both fail with the expected message |
| PHPStan | `vendor/bin/phpstan` | **Not run.** Composer packages not installed (no network). |
| Pest | — | Not present in the project. |
| MariaDB 11.8 install, upgrade, concurrency, trigger behaviour | — | **Not run.** No MariaDB server or Docker daemon available. |
| GitHub Actions workflow | — | **Not run** (requires GitHub). |
| Signed update package | — | **Not produced.** Signing requires the owner's private key, which must not be on this machine or in the repository. |

## Test changes to existing tests (disclosed)
Three existing tests were changed so that they keep testing what they tested before:
- `tests/totp_migration_runner_test.php` and `tests/v161_migration_sql_splitter_test.php`: their fake PDO now answers `GET_LOCK` and `RELEASE_LOCK` with 1 (a free lock). The splitter test also accepts those two lock queries as infrastructure. No migration assertion was weakened.
- `lang/*.php`: the two new installer labels were added, because `v140pl1_installer_test.php` checks that every key exists in all three languages.

## Final production status

**NOT READY FOR PRODUCTION.** The acceptance criteria require database install and upgrade to work. Those were not run
against MariaDB 11.8 (no database server available), so they are unverified. F-01 (high) remains open without an
owner decision. See `RELEASE_NOTES.md` for what would change this status.

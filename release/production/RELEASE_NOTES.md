# fnControl 1.6.1 — release notes (production readiness patch)

Previous version: 1.6.0 (`main`, commit `242f6f2`).
Status: **NOT READY FOR PRODUCTION** (see the final status section below).

## Changes

### Fixed
- **Migration runner is protected against concurrent runs** (F-02). A named MariaDB lock (`fncontrol_migrations`) is
  taken without waiting; a second run is refused with a clear message. The lock is released in `finally`.
- **Security headers** (F-03): `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin` on every response.
- **Production error display** (F-04): `display_errors` is off by default. `app.debug => true` in `config.php` turns it
  on for diagnosis only.
- **Installer preflight** (F-05): requires the `zip` and `fileinfo` PHP extensions, which the updater and image
  handling need. The installer labels for them were added in English, Portuguese, and Dutch.
- **Composer description** (F-16): corrected to PHP 8.3+ (was 8.5). No change to the requirement.

### Added
- `release/production/`: `INSTALL.md`, `UPGRADE.md`, `ROLLBACK.md`, `SECURITY.md`, `PRODUCTION_AUDIT_v1.6.1.md`,
  `nginx-example.conf`, and these release notes.
- `.github/workflows/ci.yml`: lint and test suite on push and pull request, plus a check that the release archive
  contains no secrets or backups (F-15). **Unverified** on GitHub from this environment.
- `config.sample.php`: commented `app.debug` option.
- Four regression tests (contract tests on the source):
  `tests/v161_migration_lock_contract_test.php`,
  `tests/v161_security_headers_contract_test.php`,
  `tests/v161_install_extensions_contract_test.php`,
  `tests/v161_production_error_display_contract_test.php`.

### Changed
- `VERSION` 1.6.0 → 1.6.1.
- Three existing tests updated for the lock queries (fake PDO answers `GET_LOCK` and `RELEASE_LOCK`; the splitter
  test treats those two queries as infrastructure). No assertion about migration content was weakened.

### Not changed (open, see the audit)
- F-01 history IP-removal trigger conflict (needs an owner decision; cannot be fixed in the migration runner).
- F-06 session check fails open on database error.
- F-07 admin 2FA silently unenforced if the TOTP key cannot be read.
- F-08 TOTP key co-located with the database and backups.
- F-09 password policy and per-account throttling.
- F-10 dependency on the supplier's licence server.
- F-11/F-12 MariaDB-only SQL; DDL is not transactional.

## Database

- **No new SQL migration in 1.6.1.** Pending migrations on an up-to-date 1.6.0 installation: zero.
- Target engine: **MariaDB 11.8**. MySQL is not supported.
- Schema and migrations 001–022 are unchanged.

## Package

- File name: `fnControl-production-patch-v1.6.1.zip` (built from the tracked files at the release commit).
- Contents: application, public web root, CLI tools, language files, SQL, data CSV, configuration sample, release
  documentation, and the root documents. **Excluded:** tests, the CI workflow, PHPStan files, historical
  `PATCH_*.md` and `CHANGELOG_*.md` files, internal module status notes, the reference image, and any `config.php`,
  secrets, backups, or runtime data.
- A `RELEASE-MANIFEST.json` (version, build, file list with SHA-256, migration list, PHP requirements) and a
  `SHA256SUMS.txt` accompany the ZIP, outside the repository.
- The ZIP is **not signed**. Signed update packages for the built-in updater must be produced by the supplier's key.

## Verification

| Check | Result |
|---|---|
| Baseline, 1.6.0: lint 208/208, tests 124/124 | Passed |
| 1.6.1: lint 212/212, tests 128/128 | Passed |
| New contract tests fail on 1.6.0 source | Verified for the migration lock and security header tests |
| PHPStan | Not run (packages not installed; no network) |
| MariaDB 11.8 install, upgrade, concurrent run, trigger behaviour | **Not run** (no MariaDB or Docker in the environment) |
| GitHub Actions workflow | **Not run** |
| Signed update round-trip | **Not run** (no signing key; not to be placed on this machine) |

## Final production status

**NOT READY FOR PRODUCTION.** Reason, with evidence:

1. The acceptance criteria require that database installation and upgrade procedures work. They have not been run
   against MariaDB 11.8 in this environment (no database server, no Docker). This is the blocking item.
2. F-01 (high): IP addresses in the audit trail are not removed after 90 days, as the retention rule says. The fix
   needs an owner decision. There is no approved mitigation yet.
3. The GitHub Actions workflow and a signed update round-trip have not been run.

What this release does: it removes two concrete risks in the code (concurrent migrations; headers and error display),
fixes an installer gap that would have failed on the first update, and writes the install, upgrade, rollback and
security documents. It is a candidate for a staging test, not a production release.

To reach READY WITH DOCUMENTED LIMITATIONS: run the install and upgrade from `UPGRADE.md` against a MariaDB 11.8
staging copy, record the results, decide F-01, and run the GitHub workflow.

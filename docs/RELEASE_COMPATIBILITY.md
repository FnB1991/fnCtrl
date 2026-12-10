# Release compatibility — fnControl

> Companion to `docs/VERSIONING_POLICY.md`. Adopted 2026-11-25, from the same historical version audit. Update
> this file whenever a release changes what it is compatible with — do not let it drift the way
> `release/production/INSTALL.md`/`UPGRADE.md`/`ROLLBACK.md` did between 1.7.1 and 1.7.3 (see the audit's finding).

## Supported upgrade paths

| From → To | Supported? | Notes |
|---|---|---|
| 1.6.0 → 1.6.1 | Yes | PATCH, direct |
| 1.6.1 → 1.7.0 | Yes | MINOR, direct |
| 1.7.0 → 1.7.1 | Yes | documented in `UPGRADE.md`'s history; mixed PATCH/MINOR content, see `VERSIONING_POLICY.md` §8 |
| 1.7.1 → 1.7.2 | Not independently documented | No dedicated `UPGRADE.md` revision exists for this hop (confirmed by git history on that file); contact the supplier before relying on this path |
| 1.7.2 → 1.7.3 | Not independently documented | Same gap as above |
| 1.7.3 → 1.8.0 | Yes | MINOR, direct, one additive migration (`023_shipment_create_attempts.sql`) |
| 1.8.0 → 1.9.0 | Yes | MINOR, direct, three additive migrations (`024_saved_filters.sql`, `025_shipments_analytics_indexes.sql`, `026_reports_permissions.sql`) |
| 1.9.0 → 2.0.0 | Yes | A navigation/layout redesign; its own `CHANGELOG.md` entry states no new permissions and no database migrations for this release. Published |
| 2.0.0 → 2.1.0 | Yes | MINOR, direct, no new migration (audience-aware "What's new" plus UI/UX re-audit fixes). Published |
| 2.1.0 → 2.1.1 | Yes | PATCH, direct, no new migration (SEC-01 fix). Published — 2.1.1 is the version currently in production |
| 2.1.1 → 2.1.2 | Yes | PATCH, direct, no new migration (Carriers address-layout CSS fix, Analytics "By status" wording fix). Merged to `main`; package built but never applied to production |
| 2.1.1 → 2.1.3 | Yes | PATCH, one package that also carries the 2.1.2 fixes, no new migration — the path for production (2.1.1), before 2.2.0 |
| 2.1.2 → 2.1.3 | Yes | PATCH, direct, no new migration (scan parser with hyphenated SH, installer `--demo`, visible product name fnCtrl) |
| 2.1.3 → 2.2.0 | Yes | MINOR, direct, one additive migration (`027_shipment_planned_transport.sql`): optional planned transport details and the automatic CMR date. Production (2.1.1) goes to 2.1.3 first. |
| 2.2.0 → 2.2.1 | Yes | PATCH, direct, CSS only, no new migration (Outbound batch-select column alignment). |
| 2.2.1 → 2.2.2 | Yes | PATCH, direct, one additive migration (`028_assign_responsible_permissions.sql`): CMR correction by diff without a reason, two opt-in assign-responsible permissions, Outbound layout fixes. |
| 2.2.2 → 2.2.3 | Yes | PATCH, direct, code only, no new migration, no new permission (2.2.2 audit fixes: bugs 1–7, D1/D2/D6, security phase 1). |
| 2.2.3 → 2.3.0 | Yes | MINOR, direct, one migration (`029_security_hardening.sql`: two `users` columns, `client_ip_header` kept for existing installs, `loading.manual_entry` copied from `loading.confirm`, orphan `admin.label_test` rows removed); one new permission. |
| 2.3.0 → 2.4.0 | Yes | MINOR, direct, no new migration, no new permission (2.3.0 review fixes, error summary sent with the licence check, installer `--answers`/`--json`, dead-code removal; four files deleted). |
| 2.4.0 → 2.4.1 | Yes | PATCH, direct, no migration (row menu clipped, activate/deactivate state, short tables on tablets) |
| 2.4.1 → 2.5.0 | Yes | MINOR, direct, no migration (New CMR customer check, letter case, background online check, bulk standardize). |
| 2.5.0 → 2.6.0 | Yes | MINOR, direct, no migration, no new permission (engineering remediation: central CSRF, schema-scoped named locks with a 24-hour legacy window, route table, default goods setting). Applied to production 2026-12-08 |
| 2.6.0 → 2.7.0 | Yes | MINOR, direct, no migration, no new permission (updates offered by the licence server: offer shown on System update, authenticated download, same validation as an upload). |
| 2.7.0 → 2.7.1 | Yes | PATCH, direct, no migration, no new permission (Licence page shows whether updates are included; System update says why nothing is offered). |
| 2.7.1 → 2.7.2 | Yes | PATCH, direct, no migration, no new permission (country names in full English from one table, CMR box 4 from the sender country, full SH unless pre-printed). |
| 2.7.2 → 2.8.0 | Yes | MINOR, direct, one additive migration (`030_email_and_api.sql`: `users.email`, `customers.email`, tables `password_links`, `api_tokens`, `api_requests`, `api_inbound`, `webhook_deliveries`, permission `shipments.email` denied for non-admin roles); one new permission. E-mail (SMTP) and the integration API, both off until switched on. |
| 2.8.0 → 2.8.1 | Yes | PATCH, direct, no migration, no new permission (e-mail line endings CRLF instead of CR CR LF). |
| 2.8.1 → 2.8.2 | Yes | PATCH, direct, no migration, no new permission (PHPStan level 9 typing). **Withdrawn: every page except sign-in answers HTTP 500; use 2.8.3.** |
| 2.8.1 → 2.8.3 | Yes | PATCH, direct, no migration, no new permission (front controller loads `typed.php` first). Recommended path. |
| 2.8.2 → 2.8.3 | Yes, after a manual fix | Replace `public/index.php` by hand first (System update does not open on 2.8.2), then apply the package. |
| 2.8.3 → 2.9.0 | Yes | MINOR, direct, one additive migration (`031_print_templates_pod.sql`), two new permissions (`shipments.templates`, `shipments.pod`, granted to Operator), licence modules `pod` and `api`. New features off by default; the API now also needs the licence module `api`. |
| 2.9.0 → 2.9.1 | Yes | PATCH, direct, no migration, no new permission (layout fixes). |
| 2.9.1 → 2.9.2 | Yes | PATCH, direct, no migration, no new permission (batch loading fix, revert loading rules, QR deprecation). |
| 2.9.2 → 2.9.3 | Yes | PATCH, direct, no migration, no new permission (PHPStan level 10 typing, no behaviour change). |
| 2.9.3 → 2.10.0 | Yes | MINOR, direct, no migration, no new permission; one optional setting `backup_include_files` (default on, no schema change). Backup format 2, restore tool, staged loading photos and POD files. |
| 2.10.0 → 2.10.1 | Yes | PATCH, direct, no migration, no new permission, no API change (cron exit codes and maintenance, backup health, free-space check, 14-day files archive retention, restore batches and `--cleanup`, no write on GET, User-Agent, documents). |
| 2.10.1 → 2.11.0 | Yes | MINOR, direct, no migration, no new permission; new API scope `shipments:read-all` (and `shipments:own`, set by fnCtrl on new tokens; existing tokens unchanged). Stricter settings: webhook address, SMTP user name needs encryption, trusted proxies (CIDR). |
| 2.11.0 → 2.11.1 | Yes | PATCH, direct, no migration, no new permission, no API change (UI layout fixes UI-01..UI-29, New CMR field errors, PWA cache name `fnctrl-static-v2`). |
| 2.11.1 → 2.11.2 | Yes | PATCH, direct, no migration, no new permission, no new setting (API follows the licence state, API error field names, installer cron summary and integrity baseline, three System health lines). |
| 2.11.2 → 2.11.3 | Yes | PATCH (hotfix), direct, one migration (`032_scan_events_group_scope.sql`: `scan_events.sh_expected` VARCHAR(32) → VARCHAR(1024)), no new permission, no new setting, no API change (combined loading of 3+ shipments, 30-shipment limit, scan error classification). |
| 2.11.3 → 2.12.0 | Yes | MINOR, direct, no migration, no new permission, no new setting, no REST API change (Outbound loading workflow: Loading column, select-all, contextual bar, scan page steps and per-shipment progress, Stop and reset scans; internal scan endpoint adds `not_pending_sh`). Current `UPGRADE.md` |
| 2.3.0 → 2.4.1 | Yes | One package that also carries 2.4.0, for an installation that did not apply 2.4.0; same notes as 2.4.0 |
| Skipping two or more MINOR versions in one package | Not built or tested | The update engine's `requires` check (exact-string match, see `VERSIONING_POLICY.md` §5) refuses this by construction; always apply the latest package for each intermediate version |

## Environment requirements by release

| Version range | PHP | Database | Required PHP extensions |
|---|---|---|---|
| 1.6.0 – 2.7.2 | 8.3+ (CI on 8.3 and 8.5; production runs 8.5) | MariaDB 11.8 (production; CI integration test on 11.8) | `pdo_mysql`, `sodium`, `mbstring`, `gd`, `zlib`, `json`, `posix`, `zip`, `fileinfo` — enforced by `FN_INSTALL_EXTENSIONS` in `app/core/install.php` and by the update engine's extension preflight. Unchanged through 2.0.0, 2.1.0, 2.1.1, 2.1.2, 2.1.3 and 2.2.0 — none of those releases added a dependency on a PHP extension not already in this list. |

**Branch status, as of this revision (2026-12-08):** `origin/main` carries everything up to 2.6.0 (PR #26, merge
`e459925`). **2.6.0 is the version running in production** (applied 2026-12-08 with the 2.5.0 → 2.6.0 package, from
project records). 2.7.0 is on its own branch until it is merged; its packages are built unsigned and must be signed
in fnAdmin before use. Tags from v2.0.0 on have not been created yet (`VERSIONING_POLICY.md` §9).

**Test environment:** until 2.5.0 the automated suite ran only against SQLite. Since 2.6.0, CI also runs the
MariaDB 11.8 integration test (`tests/mariadb_integration_test.php`, `docs/TESTING.md`); releases before 2.6.0 were
validated on MariaDB only by hand, as noted in each release's PR.

## Update-engine protocol compatibility

All releases from 1.7.0 onward use manifest **format 2** (`app/core/system_updates.php`). 1.6.x releases predate
format 2; this repository's git history does not show what format, if any, update packages used before 1.7.0 (see
the historical audit, section A) — treat upgrading directly from a 1.6.x installation as **not verifiable from
this repository** and confirm with the supplier first.

## Licence-protocol compatibility

The licence-check protocol and the trusted key set (`product_update_public_keys()` in `app/core/product.php`)
have not changed in any release covered by this document (1.6.0 through 2.7.2). The FNCTRL Analytics
module (1.9.0) is gated through the existing `license_perm_allowed()` check, not a new protocol. 2.4.0 adds an
optional `errors` summary to the check request (ignored by fnAdmin before 1.5.1). 2.7.0 reads the `update` offer that
fnAdmin 1.5 and later already put in the signed status answer, and downloads offered packages from
`/api/update-download.php`; with an older fnAdmin there is simply no offer. 2.7.1 reads the optional `info.updates`
flag (fnAdmin 1.5.4 and later); without it the Licence page shows no Updates row. The formats are pinned by
`tests/contract/` (identical copies in fnAdmin and the fnCtrl Installer).

## Database migration compatibility

| Version | New migrations introduced | Notes |
|---|---|---|
| 1.7.0 | Migration runner itself introduced (named lock, shared splitter) | `sql/migrations/001`–`009` are folded into `sql/schema.sql` for fresh installs (see `app/core/install.php`); `010` onward run through the migration runner on both fresh installs and upgrades |
| 1.7.1 – 1.7.3 | None recorded as new in `CHANGELOG.md` | Not independently re-verified file-by-file in this audit; based on the published changelog entries |
| 1.8.0 | **One: `023_shipment_create_attempts.sql`** | Purely additive (`CREATE TABLE IF NOT EXISTS`, no change to any existing table or column); adds the idempotency store behind the shipment-creation double-submission fix. Added **after** this row previously (and incorrectly) stated "None" — that line was written before the 1.8.0 branch gained this migration in a later commit on the same branch; see the post-implementation audit of commit `67b1aca` (2026-11-25) for how the discrepancy was found. Now published (merged to `main`). |
| 1.9.0 | **Three: `024_saved_filters.sql`, `025_shipments_analytics_indexes.sql`, `026_reports_permissions.sql`** | All additive — a new table, two indexes only, and new permission rows — behind the FNCTRL Analytics module. Published (merged to `main`; `main`'s `VERSION` is currently 1.9.0). |
| 2.0.0 | None | Navigation/layout redesign; its own `CHANGELOG.md` entry states no database migrations. Published |
| 2.1.0 | None | Audience-aware "What's new" plus UI/UX re-audit fixes; no schema change. Published |
| 2.1.1 | None | SEC-01 fix is logic-only (`app/core/auth.php`, `app/core/totp.php`); no schema change. Published |
| 2.1.2 | None | CSS fix (`public/assets/app.css`) and lang-string fix (`lang/{en,pt,nl}.php`, `app/views/reports.php`); no schema change |
| 2.1.3 | None | Scan-parser, installer and product-name fixes; no schema change |
| 2.2.0 | **One: `027_shipment_planned_transport.sql`** | Purely additive: four NULL-able `shipments` columns (`planned_pickup_date`, `planned_driver_name`, `planned_truck_plate`, `planned_trailer_plate`). The 2.2.0 code checks for them (`shipment_planned_transport_ready()`) and works before the migration has run. Safe to leave in place after a files-only rollback to 2.1.3 |
| 2.2.1 | None | Outbound CSS alignment fix; no schema change |
| 2.2.2 | **One: `028_assign_responsible_permissions.sql`** | Data only: `INSERT IGNORE` of `shipments.assign_responsible` and `loading.assign_responsible` as denied (`allowed=0`) for every non-admin role; no table or column change. Safe to leave in place after a files-only rollback to 2.2.1 (2.2.1 does not know these permissions and ignores the rows) |
| 2.2.3 | None | Audit and security fixes in PHP, CSS, JS and language files; no schema change, no new permission rows |
| 2.3.0 | **One: `029_security_hardening.sql`** | Additive: `users.totp_failed`, `users.totp_locked_until` (defaults); `settings.client_ip_header` only on installs with users; `loading.manual_entry` rows copied from `loading.confirm`; `admin.label_test` rows deleted. Safe to leave in place after a files-only rollback to 2.2.3 (see `ROLLBACK.md`). `ls sql/migrations/*.sql \| wc -l` = **30** |
| 2.4.0 | None | Code, language and CSS changes only; no schema change, no new permission rows. Still 30 migrations |
| 2.4.1 | None | No schema change |
| 2.5.0 | None | No schema change, no new permission rows. Online check results are cached as files in `storage/verification/cache/` (no table). Still 30 migrations |
| 2.6.0 | None | No schema change, no new permission rows, no new settings row (the optional `cmr_default_goods` is written only when an administrator sets it). Still 30 migrations |
| 2.7.0 | None | No schema change, no new permission rows. The licence check writes the setting `update_offer` (empty when nothing is offered). Still 30 migrations |
| 2.7.1 | None | No schema change. The stored check details (`license_online_info`) may now hold `updates`. Still 30 migrations |
| 2.7.2 | None | No schema change, no new permission rows. New optional setting `cmr_sh_preprinted_prefix` (missing = "NL", the old behaviour; new installations write ""). Still 30 migrations |
| 2.8.0 | `030_email_and_api.sql` | Additive: `users.email`, `customers.email`, tables `password_links`, `api_tokens`, `api_requests`, `api_inbound`, `webhook_deliveries`, permission `shipments.email`. 31 migrations |
| 2.8.1 | None | No schema change, no new permission rows. Still 31 migrations |
| 2.8.2 | None | No schema change, no new permission rows. Still 31 migrations |
| 2.8.3 | None | No schema change, no new permission rows. Still 31 migrations |
| 2.12.0 | None | No schema change, no new permission rows, no new setting. Still 33 migrations |
| 2.11.3 | `032_scan_events_group_scope.sql` | Widens `scan_events.sh_expected` from VARCHAR(32) to VARCHAR(1024) (no index on the column; existing values kept; harmless when run again). No new permission rows, no new setting. 33 migrations |
| 2.11.2 | None | No schema change, no new permission rows, no new setting. Still 32 migrations |
| 2.11.1 | None | No schema change, no new permission rows, no new setting. Still 32 migrations |
| 2.11.0 | None | No schema change, no new permission rows. New setting rows only when used (`license_offline_mail`); API scopes are strings in `api_tokens.scopes`. Rate counters reuse `login_attempts` (markers `:password-reset`, `:pod`, `success=1`). Still 32 migrations |
| 2.10.1 | None | No schema change, no new permission rows, no new setting. Still 32 migrations |
| 2.10.0 | None | No schema change, no new permission rows (new setting row `backup_include_files` only when saved). Still 32 migrations |
| 2.9.3 | None | No schema change, no new permission rows. Still 32 migrations |
| 2.9.2 | None | No schema change, no new permission rows. Still 32 migrations |
| 2.9.1 | None | No schema change, no new permission rows. Still 32 migrations |
| 2.9.0 | `031_print_templates_pod.sql` | Additive: tables `shipment_templates`, `shipment_files`, `shipment_pod`; columns `shipments.seal_number`, `delivery_status`, `delivered_at` (new permissions `shipments.templates`, `shipments.pod` take their defaults from the catalogue; no rows). 32 migrations |

**Process note (added 2026-11-25):** the line above was wrong for several commits because a later change added a
migration to an already-labelled "1.8.0" branch without this file being revisited. Before any release is tagged
or its package is built, re-run `ls sql/migrations/*.sql | wc -l` against the exact commit being released and
confirm it matches what this table and `UPGRADE.md`/`ROLLBACK.md` state — do not trust this file's own prior
entry without that check.

**Migration file count (corrected 2026-11-25, found during the PR #3 pre-merge audit; re-verified 2026-11-28 during
the repository cleanup audit):** `ls sql/migrations/*.sql | wc -l` returns **27** as of 2.1.3,
up from 24 at 1.8.0 — the three added in 1.9.0 (`024_saved_filters.sql`, `025_shipments_analytics_indexes.sql`,
`026_reports_permissions.sql`) account for the difference; nothing was added in 2.0.0, 2.1.0, 2.1.1, 2.1.2 or 2.1.3. The
numbering only reaches `026` because two files share the numeric prefix `009`: `009_cmr_carton_unit.sql` and
`009_label_templates.sql` (both pre-existing, predating 1.8.0 — not introduced or touched by any release since).
This is not a defect: the migration runner (`app/core/migrations.php`) tracks applied migrations by each file's
full filename (`basename($file)`, recorded in `schema_migrations.version`), not by its numeric prefix, so both
`009_*` files are applied and tracked as two independent migrations regardless of sharing a number; `glob()` (used
with no `GLOB_NOSORT`) lists them in a stable, deterministic alphabetical order. Do not rename or renumber either
file to "resolve" the duplicate — doing so would change the `version` string already recorded for it in
`schema_migrations` on every existing installation and make the runner treat it as a new, unapplied migration.
When counting migrations for a release, count files, not numbers: 27 files, 26 distinct leading numbers, one of
them (`009`) used twice.

## Rollback compatibility

Every tagged release should have a `release/production/ROLLBACK.md` that reflects it. This audit confirms that,
as of 2026-11-25, `ROLLBACK.md` had not been updated past the 1.7.1 wording until this release's documentation
pass (`docs/incident-2026-11-23-remediation.md` §5 and this file's own adoption) — treat any rollback document
older than a release's own merge commit as unverified for that release until it is checked.

## fnAdmin / multi-installation compatibility

**Not verifiable from this repository.** `fnAdmin` (the module that signs update packages and tracks licences per
customer installation) is separate code that this audit did not have access to. Before changing any version
identifier that `fnAdmin` might record per customer — including creating the historical tags recommended in the
versioning policy — confirm with whoever maintains `fnAdmin` that nothing there keys off the exact tag history of
this repository.

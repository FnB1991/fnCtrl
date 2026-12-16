# Changelog

## 2.13.1

PATCH release. Package: `2.13.0 → 2.13.1`. No migration, no new permission, no new setting.

Changed
- LIC-02: when the licence is the reason an action is refused, the message says so. In read-only mode (trial ended
  or licence expired) pages and JSON calls (pallet scan, loading confirmation and the rest) now answer "Not
  available: fnCtrl is in read-only mode because the licence is not active … Viewing and printing still work. Ask
  your administrator to renew the licence." instead of "You do not have permission for this action."; a missing
  module (Dock Control, fnCtrl Analytics) names the module. The check follows permission dependencies, so "Save as
  template" also explains read-only mode. Refusals by role or user permissions keep the old message.
- LIC-04: `shipments.templates` is now a read-only write permission. It depended on `shipments.create`, but an admin
  skips dependencies, so an admin could still save and edit shipment templates in read-only mode.
- LIC-03 (owner decision): recording a proof of delivery stays allowed in read-only mode, on purpose, so deliveries
  already on the road can be closed. It was already the case; it is now documented and pinned by a test. A POD is
  accepted only for a loaded shipment without a POD, and nothing can be loaded while read-only.
- LIC-05: a short licence is no longer "expiring" from its first day. The warning window is a quarter of the licence
  term (at least 3, at most 30 days), so the 14-day licence issued when an installation is approved warns in its last
  3 days; a licence of 120 days or more still warns 30 days before the end.
- INP-01 (issue #55): loading, delivery and POD files are refused for an empty, unknown or cancelled shipment, checked
  inside the same locked transaction that stores them; nothing is written.
- LOG-04 (issue #57): a failed sign-in with a name that is no user's login (often a password typed into the login
  field) is stored in `login_attempts` and in lockout history rows as a keyed hash (`?` + 16 hex), never as typed.
  Repeated attempts with the same text still count together for the rate limits. The Users page shows "Not a user
  login (hidden)" for these rows. Rows written before 2.13.1 expire with the usual 30-day housekeeping.
- R-01 (issue #50): `bin/fncontrol-restore.php --files` reports files already present with the same content as
  `skipped_identical` (JSON report and CLI line), so "Files restored: 0" says why.
- PERF-08: a search for a complete shipment number or CRN on the Shipments page is answered from the unique indexes
  (shipments primary key, `shipment_refs.crn_unique`), not by comparing every column of every shipment in the window.
  Measured on 20,000 shipments: page 110–120 ms → 10 ms. When an exact match exists, only that shipment is listed
  (case-insensitive); when it is outside the date window or the filters, the usual text search runs, so no search
  finds less than before. Free-text search is unchanged (needs a search index, planned with a migration).

Documentation
- `ROLLBACK.md`: new "2.12.1 → 2.12.0" section; the manual rollback path must delete files a release added
  (`app/core/cache.php` from 2.12.1, `app/core/license_register.php` from 2.13.0). "Rollback latest files" already
  removes them.
- `INSTALL.md`: the licence-check start offset is per installation but not unique; above about 45 installations on one
  server some share a second.

## 2.13.0

MINOR release (installation registration with fnAdmin). Package: `2.12.1 → 2.13.0`. **No migration, no new permission.**
Needs fnAdmin 1.6.0 and the path `/api/register.php` in the Cloudflare tunnel rule of the licence host.

Added
- An installation without a licence registers itself with the supplier's fnAdmin (`POST /api/register.php`) every
  minute from the licence-check cron (or from page requests when cron is not running). The supplier approves it with a
  trial or paid licence, which is delivered in the signed answer and installed automatically after the same checks as a
  pasted licence, or blocks it. From then on the normal online check takes over.
- Installation key: an Ed25519 key pair created once per installation (setting `install_key`). Every registration
  request is signed with it, so fnAdmin can tell the installation from someone who only copied its installation code,
  and detect a copied installation answering from a second server.
- New state: an installation blocked by the supplier through its registration is blocked like a revoked licence
  (only the Licence page for administrators). Without contact nothing changes: the local trial runs as before.
- Licence page (no licence installed): "Registration with the supplier" card with the state, last contact, last error,
  the list of data that is sent, and **Contact the supplier now**.
- Sent: installation code, installation public key, domain (canonical base URL), fnCtrl/PHP/database versions, number
  of active users, company name (sender name) and the first administrator's e-mail address. Never shipments,
  customers, addresses or user names.

Changed
- Installer: the first administrator's e-mail address is required (command line, `--answers` files and the installer
  panel). The final output says that the installation registers itself with the supplier.
- `bin/fncontrol-license-check.php` prints `register:<result>` when no licence is installed.

Fixed
- Installer: the first administrator's e-mail address was asked (and read from answers files) but never saved on the
  user. It is now stored, lower-cased.

## 2.12.1

PATCH release (performance and operations; PERF-01 to PERF-07, OPS-01). Package: `2.12.0 → 2.12.1`. **No migration,
no new permission, no new setting.** Business rules, permissions, transactions, audit events, the REST API and every screen are unchanged.
Measured on a copy with 20,000 shipments (MariaDB 11.8, database time per request, median of 20): Shipments list
52.5 → 1.7 ms, Dashboard 29.9 → 3.8 ms, session check 0.34 → 0.21 ms; every page view had one database write, now
one per minute and session.

Changed
- PERF-01, Shipments list: shipments are filtered, counted and paged on their own table. Before, every shipment of the
  90-day window was joined with its references, grouped, sorted and then cut to 50 rows, and the page count grouped
  them a second time. The references of the 50 rows are now read per row, and a reference search is an `EXISTS`. A
  search that matches only one reference of a shipment now shows all its active references in the CRN column (before,
  only the matching one).
- PERF-02, sessions: `user_sessions.last_seen_at` is written at most once a minute per session
  (`FN_SESSION_SEEN_WRITE_SECONDS`) instead of on every request. It only feeds the 2-day housekeeping of abandoned
  rows. The revocation check still runs on every request.
- PERF-03, session timer in the browser: a visible tab asks the server once a minute (every 12 s only in the last
  minute before the warning), a hidden tab only when its own estimate runs out, and one tab's answer is shared with
  the other tabs of the browser; a tab that becomes visible again asks at once. Before, every open tab asked every
  12 s, in the background too.
- PERF-04, schema checks: a column found in `information_schema` is remembered for a day in `storage/cache/`
  (`db_columns.json`), so an up-to-date database is no longer asked on every request. Only "exists" is kept, together
  with the database it describes (host, port and name of `config.php`; another database starts empty); running
  migrations and a database restore clear the cache. SQLite test doubles never use it.
- PERF-05, Dashboard: the 90-day "top customers" and "top carriers" lists are computed at most once every 5 minutes
  per installation (`storage/cache/dashboard_top.json`). The counters (pending, loaded today, created today, this
  month, overdue) stay live.
- New folder `storage/cache/` (created on demand, `0750`, never in a backup, safe to delete at any time).
- PERF-06, licence-check cron: when started by cron (no terminal), `bin/fncontrol-license-check.php` first waits a
  fixed 0–44 seconds derived from the installation folder, before it loads anything or opens the database, so
  installations on one server no longer all start in the same second of every minute (in a test with 30 installations
  on 2 vCPU this was the difference between failing and passing). `--no-delay` skips the wait; the cron line stays
  `* * * * *`.
- PERF-07, password hashing: Argon2id now uses the OWASP Password Storage Cheat Sheet minimum (`m=19456` KiB, `t=2`,
  `p=1`) instead of PHP's default (`m=65536`, `t=4`). One sign-in takes about 40 ms and 19 MiB instead of about
  250 ms and 64 MiB, so many sign-ins at the start of a shift no longer push a shared server into swap. Existing hashes
  still verify and are re-hashed with the new settings at the next successful sign-in (the existing upgrade path).
- OPS-01, installer answers file (`--answers`, used by the fnCtrl Installer panel): new optional object
  `"network": {"behind_cloudflare": true|false, "trusted_proxies": "…"}`, so a new installation behind Cloudflare
  records real client addresses from its first request (before, it always started with "Behind Cloudflare" off and
  every user behind a tunnel shared one address for lockouts and the audit log). Both values use the rules of
  General Settings (exact addresses or CIDR ranges, nothing wider than /8 or /16); an invalid value stops the
  installation before anything is written (`install_err_network`). Without the object nothing changes.
- `INSTALL.md` §10: server settings for several installations on one server (OPcache size per installation, MariaDB
  `max_connections`, `table_definition_cache` and buffer pool, PHP-FPM per site) and the licence-cron spread.

Not changed (measured): loading the application code on demand or through `opcache.preload`. With OPcache on, all
core files and the language file load in 0.1–0.5 ms per request, and a preload would be shared by every site of
the PHP-FPM server (CloudPanel runs one per PHP version), which breaks with two installations of different versions.

## 2.12.0

MINOR release (new loading workflow on Outbound and the scan page; UX-01, UX-01B). Package: `2.11.3 → 2.12.0`.
**No migration, no new permission, no new setting.** Business rules, permissions, transactions, audit events and the
REST API are unchanged. The internal scan endpoint (`loading-scan-api`) adds one response key, `not_pending_sh`.

Added
- Outbound: page heading "Outbound loading", an instruction line on how to load one shipment and several shipments
  together, and a **Loading** column with the derived state of each shipment (Not started, In progress · x/y, Ready
  to confirm, No pallets to scan) and the action named for it: **Start loading**, **Continue loading** or **Confirm
  loading**. The action left the Carrier column. States are derived from scanned pallets; no state is stored.
- Load together: a select-all checkbox in the header (also above the cards on tablets and phones) and a contextual
  bar with the number of shipments, their pallets (and how many are scanned), the next step and one primary action
  that follows the selection: **Start loading selected shipments (n)**, **Continue loading selected shipments (n)**,
  or **Confirm selected loading (n)** once every pallet of every selected shipment is scanned; **Clear selection** is
  secondary. More than 30 shipments are refused in the bar before any request. Viewers see no selection controls.
- Scan page: title "Loading · SH" or "Combined loading · n shipments", a two-step indicator (1 Scan pallets,
  2 Confirm loading), per-shipment progress (x/y pallets, n missing or Complete) and an overall line above the scanner.
  Every scan message names its shipment ("NL2612-0005 · Pallet 1 scanned successfully · 5 of 11"; "STOP: This pallet
  belongs to NL2612-0001, which is not part of this loading.").
- Combined confirmation is shown locked ("Confirmation unlocks when every pallet is scanned." plus the remaining
  pallets per shipment) until the whole group is scanned; the server still refuses an incomplete group.
- When a shipment of the session is no longer pending, the page names it, stops scanning and offers **Back to
  Outbound** (all-or-nothing, unchanged).

Changed
- "Cancel loading" is now **Stop and reset scans**, placed with the scans it resets. For a combined loading the dialog
  lists the shipments and says that pallets scanned earlier or in another session are reset too (the reset scope is
  unchanged).
- The success message names the loaded shipments and says how to undo a loading (open the shipment, Revert).
- A combined loading preselects the carrier only when every shipment has the same planned carrier; the Outbound batch
  dialog does the same.
- Confirm buttons (single, combined, Outbound batch) accept one press: they show "Saving…" until the server answers.
- Disabled buttons now look disabled everywhere (neutral surface, dashed outline); before, a disabled primary button
  kept its accent colour.

Fixed
- Outbound batch dialog (UX-01B, B-10): the field labels and fields were laid out side by side in columns; each label
  is now above its field. The shipment list reads "SH · customer" and the title is singular for one shipment.

## 2.11.3

PATCH release (hotfix). Package: `2.11.2 → 2.11.3`. **One migration (`032_scan_events_group_scope.sql`), no new
permission, no new setting, no API change.**

Fixed
- Combined loading (UX-01B, B-0): a scan session for three or more shipments ("Scan selected together") could not save
  any scan. `scan_events.sh_expected` was `VARCHAR(32)`, the length of one SH, and the session records its full SH list
  there; MariaDB refused the longer value (error 1406), the server answered 503 and the page kept retrying with "Check
  the connection". Migration 032 widens the column to `VARCHAR(1024)`; existing rows are kept.
- Scan errors are classified (UX-01B): a request that never reaches the server still says "check the connection" and
  is queued and resent. A refused request (HTTP 4xx: validation, permission, business rule) shows the server's reason
  and is not retried. A server error (HTTP 5xx) says so, is retried three times (3, 6 and 12 seconds) and then stays
  queued on the device until the next scan or a reload. The confirmation and "Cancel loading" requests no longer show
  the connection message for a server answer.

Added
- A combined loading includes at most 30 shipments (`LOADING_GROUP_MAX_SHIPMENTS`, `app/core/loading_group.php`). The
  combined scan page, each scan, "Cancel loading" and both group confirmations refuse a larger group with a clear
  message (HTTP 422) before anything is written. 30 SH of up to 32 characters fit the widened column; a full trailer
  holds 33 EUR pallets.

## 2.11.2

PATCH release. Package: `2.11.1 → 2.11.2`. **No migration, no new permission, no new setting.** Defects found by the
2.11.1 commercial readiness validation (clean installation from the release ZIP, full licence lifecycle against a test
licence server, operational walkthrough).

Fixed
- Licence and API (LIC-01): the integration API followed the licence module but not the licence state. A blocked
  installation (licence revoked, customer suspended, or no valid online answer for more than 7 days) kept accepting and
  serving orders, and a read-only installation (licence or trial ended) kept accepting writes. Now a blocked installation
  answers every API request with `403 licence_blocked`, and a read-only one answers reads and refuses writes with
  `403 licence_read_only`, exactly like the screens.
- API validation errors (API-01): `errors[].field` of `422 validation_failed` was always empty for the checks shared
  with the New CMR form. It now names the API field (`consignee.company`, `gross_weight_kg`, `references[0].crn`, …).
- Installer (INST-03): the summary named only the housekeeping job. It now prints every scheduled job: the licence check
  (required, every minute), housekeeping, the daily backup and webhook retries.
- Integrity (MON-01): a new installation had no integrity baseline until its first update, so the Integrity page listed
  every file as "Extra". The installer now records the baseline of the installed files.
- Setup wizard (UX-01): the introduction said "three short steps"; the wizard has four (EN, PT, NL).
- History (UI-30): changes to the settings CSV separator, loading photos, proof of delivery, POD notification address
  and "Install as a phone app" were listed with their internal key (`pod_enabled`) instead of the setting's label.

Added
- System health (MON-02..04): three lines that were only visible on other pages: the licence state (amber when it ends
  soon, is in its grace period or was not confirmed online for 3 days; red when read-only or blocked), webhook deliveries
  (failed in the last 7 days and waiting for a retry, when a webhook address is set) and whether the integrity baseline
  exists.

## 2.11.1

PATCH release. Package: `2.11.0 → 2.11.1`. **No migration, no new permission, no new setting, no API change.** UI
quality remediation of the 2026-12-09 visual QA audit (UI-01 to UI-29, PR 41).

Fixed
- CMR preview boxes in the Correct dialog are positioned through `data-box` attributes instead of a nonced `<style>`
  block (UI-01).
- Webhook event labels for `delivered` and `refused` in History (UI-04).
- Tables and responsive layout at 1920 to 375 px (UI-02 to UI-26 group): stacked tables with `data-label` on phones,
  dates and quantities that wrap correctly, long logins and e-mail addresses break with `h_wbr()`, shipment history
  cards on phones and wrapped webhook event rows.
- Brand mark as inline SVG, shorter search placeholder on narrow screens, menu alignment, footer and copy fixes
  (UI-08 to UI-29 group).
- New CMR: validation errors as a list at the top and a note beside each field (UI-11). `validate_shipment()` also
  returns a field map and throws `ShipmentValidationException` (extends `RuntimeException`, same message).
- Analytics filter width and the empty Check customers card (UI-14, UI-21).
- Installed phone app (PWA): the service worker cache name is now `fnctrl-static-v2`, so installed apps drop the old
  cache and show the updated offline page.

## 2.11.0

MINOR release. Package: `2.10.1 → 2.11.0`. **No migration, no new permission.** One new API scope
(`shipments:read-all`, plus `shipments:own` set by fnCtrl) and stricter validation of three settings. Focus: security
and API after the 2.10.0 post-deployment audit (R6, R5, R16, R7, R11, R9, R10, R8, R14).

Security
- API order isolation (owner decision O2): a token created from 2.11.0 reads, lists, downloads the CMR of and cancels
  only the orders it sent (scope `shipments:own`, added by fnCtrl). Reading every token's orders needs the scope
  `shipments:read-all`, ticked explicitly when the token is created (it also needs `shipments:read`); such a token still
  cancels only its own orders. Tokens created before 2.11.0 keep their behaviour. Another token's order answers exactly
  like a missing one (`404`).
- Webhook requests (SSRF): every private, loopback, link-local, CGNAT, documentation, benchmark, multicast and reserved
  IPv4 range and every non-global IPv6 range (also IPv4-mapped, IPv4-compatible, NAT64, 6to4, Teredo) is refused. The
  host name is resolved once (A and AAAA), every address must be public, and the connection is pinned to the checked
  address with SNI and certificate verification on the host name, without proxy or redirects (DNS rebinding cannot
  redirect it). The same rules apply without cURL. A typed private IP is refused when saving.
- SMTP: a user name needs STARTTLS or SSL/TLS. Email settings refuse a user name with encryption "none"; an older
  configuration with both is refused before connecting and shown red in System health. A relay without user name still
  works without encryption.
- "Forgot password?": every request counts towards 10 per IP address per hour, also for unknown names, and the e-mail
  is sent after the answer (PHP-FPM/LiteSpeed), so the answer time does not reveal whether the account exists.
- Proof of delivery: the IP kept with a record is truncated like History IPs (IPv4 /24, IPv6 /64); the public page
  accepts at most 20 posts per IP address per hour (`429`).
- Trusted proxies (owner decision O1): exact addresses and IPv4/IPv6 CIDR ranges (at least /8 and /16); invalid entries
  refuse the save. `X-Forwarded-Proto: https` is believed by the API only from a trusted proxy. No provider is assumed.

Changed
- Webhook delivery is claimed atomically before sending: parallel workers (cron and the end of a web request) never
  send the same delivery twice at the same time. Delivery is documented as at-least-once.
- `GET /v1/shipments` reads a page with three queries instead of two per order; the JSON is unchanged.
- Loading photos are kept 365 days (owner decision O3); housekeeping removes the row first and then the file, never
  during maintenance, and deletes only regular files inside `storage/shipment-files`. The 2-year POD purge uses the
  same safe delete.

Added
- Licence: when no valid answer arrived for 3 days and again at 6 days, every active administrator with an e-mail
  address gets one e-mail (when e-mail is set up). `INSTALL.md` §9 describes the offline period.

## 2.10.1

PATCH release. Package: `2.10.0 → 2.10.1`. **No migration, no new permission, no API change.** Focus: operations
and recovery after the 2.10.0 post-deployment audit (R1, R2, R3, R4, R12, R13, R19).

Fixed
- During maintenance every cron tool stopped silently with exit code 0 (the maintenance redirect of the web
  interface ended the command-line process). Now the backup and the licence check keep running; housekeeping does
  nothing (no purges, no orphan sweep, no webhook delivery) and exits 4 with the reason on stderr; other command-line
  tools exit 4 except the admin recovery tools (`fncontrol-2fa-reset.php`, `fncontrol-protect-user.php`). A missing
  `config.php` gives exit 3 on stderr instead of exit 0. `pod_purge_old()`, the orphan sweep and backup retention
  refuse by themselves during maintenance.
- A GET no longer writes to the database: `?lang=` changes the session only (the page saves the user's language with
  a CSRF-checked POST, endpoint `language-save`), and the "Print N CMRs" button of the Shipments page is a POST form;
  the print history is written only on that POST.
- The address-check User-Agent was a fixed `fnControl/1.2.6-pl4 (cmr.fnsolutions.online)` for every installation; it
  is now `fnCtrl/<version> (<host of app.base_url>)`.

Added
- System health: "Daily backup job" (warns when the last scheduled backup is 26 hours old or older), "Latest shipment
  files archive" (failed, missing or incomplete archive, files missing on disk), and "2FA key included in backups"
  shown whenever users have 2FA (no encryption key, shipment files off, or latest archive without the key).
- Free-space check before the files archive: when the disk is too full the dump is kept, the archive is skipped, the
  reason goes to the manifest, History and System health, and the backup tool exits 2.
- `bin/fncontrol-restore.php --cleanup`: after a failed restore it drops the tables that run created (and only those).
- `ROLLBACK.md` §4: moving shipment files back from `.orphaned/` after restoring an older backup.

Changed
- Shipment files archives are kept 14 days (the newest archive always); database dumps and manifests keep the normal
  retention (default 30 days). No retention runs during maintenance.
- Restore sends up to 1,000 rows of a table per multi-row INSERT: 200,235 statements in 3.5 s instead of 28.7 s on the
  same test machine. A failed batch leaves none of its rows; the error names its lines.
- `INSTALL.md` and `SECURITY.md` titles no longer name 2.2.0; `docs/SPEC.md` header and the README CI description
  corrected; `INSTALL.md` lists the exit codes of the scheduled jobs.

## 2.10.0

MINOR release. Package: `2.9.3 → 2.10.0`. **No migration, no new permission.** One new optional setting
(`backup_include_files`, default on; stored in `settings`, no schema change). Focus: data integrity and recovery.

Added
- `bin/fncontrol-restore.php`: checks a backup (`--verify-only`) and restores it into an **empty** database
  (`--target-db <database>`, default the database in `config.php`, which then also requires maintenance mode). It never
  drops or overwrites anything, restores the files archive (`--files`, `--files-dir`) without overwriting a different
  file, and the 2FA key only with `--restore-secrets`. It also restores format-1 dumps written by 2.9.3 and older
  (foreign key checks off, non-strict `sql_mode`, utf8mb4, history triggers re-created). A JSON report goes to
  `storage/logs/`. There is no restore in the web interface, and the server never decrypts a backup.
- Backup set: `<name>.manifest.json` (format, tables, row counts, triggers, last migration, SHA-256) next to every dump;
  the daily backup also writes `<name>.files.tar.gz[.fncb]` with shipment photos, POD signatures and documents and the
  label logo. `storage/secrets/totp.key` is included **only when the set is encrypted**.
- General Settings › System: "Include shipment files in scheduled backups" (on by default).
- System health: latest backup complete, backup folder size, history triggers present, shipment files missing,
  2FA key not backed up.
- `bin/fncontrol-backup.php --verify <file>`; `bin/fncontrol-housekeeping.php --check-files`.
- Daily housekeeping moves shipment files that no record points to (older than 24 hours) to
  `storage/shipment-files/.orphaned/<date>/` and deletes them after 30 days.

Changed
- Backup format 2: one consistent snapshot (`START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY`) on its own
  connection, `SET NAMES utf8mb4`, foreign key checks off during the load, generated columns left out, history
  triggers included (without `DEFINER`), an end marker, written to `.partial` and renamed when complete; rows are read
  unbuffered. Only one backup runs at a time.
- Loading photos and proof of delivery: files are staged first and committed inside the same locked transaction as the
  record. If a photo cannot be saved, the whole loading (or delivery) is refused and nothing is recorded; a staged file
  is removed when the record fails. Proof of delivery re-checks the shipment inside the lock, so two receivers at the
  same time record one delivery. The webhook and e-mail are sent only after the commit.
- `bin/fncontrol-backup-decrypt.php` checks the decrypted dump (gzip and end marker) and exits with 8 if it is damaged.
- `bin/fncontrol-backup.php` exits with 2 when the database dump succeeded but the files archive failed.

Fixed
- A backup written by 2.9.3 and older could not be restored as documented: foreign key error 150 (alphabetical table
  order), error 1906 on the generated column `shipment_refs.crn_unique`, double-encoded text with a non-utf8mb4 client,
  and the history triggers were missing. Format-2 backups restore with plain `mysql` as well as with the new tool.

## 2.9.3

PATCH release. Package: `2.9.2 → 2.9.3`. **No migration, no new permission, no visible change.** PHPStan raised from
level 9 to **level 10** (the maximum), with no baseline and no ignored errors.

Changed
- Database rows are read through `fetch_rows()` / the new `fetch_row()` (`app/core/typed.php`), so every row is typed
  `array<string,mixed>`; casts of mixed values use `to_str()` / `to_int()` (same result as the cast for scalars).
- Static caches (`static $x`) carry their type; the `WeakMap` lock registries are created with their type.
- `app/core/backup_crypto.php` loads `typed.php` itself, so the stand-alone backup tools
  (`bin/fncontrol-backup-key.php`, `bin/fncontrol-backup-decrypt.php`) keep working.
- Shipments list: an unreadable CMR date shows empty instead of 01-01-1970.

## 2.9.2

PATCH release. Package: `2.9.1 → 2.9.2`. **No migration, no new permission.** Fixes found in a full check of the
application before raising PHPStan to level 10.

Fixed
- Outbound loading: confirming two or more shipments in one batch failed with a database error (duplicate history
  event id) after the first shipment had already been marked loaded. Every shipment in a batch now gets its own
  history event; the batch keeps one shared loading id.
- Revert loading is no longer offered, and is refused by the server, once a delivery is recorded for the shipment.
- Revert loading now also clears the seal number.
- QR codes (CMR, proof of delivery) no longer raise a PHP deprecation notice ("implicit conversion from float to int")
  in the bundled PHP QR Code library.
- User dialog: the login field pattern was rejected by current browsers (console error) and therefore not checked
  in the browser; it is valid again.

## 2.9.1

PATCH release. Package: `2.9.0 → 2.9.1`. **No migration, no new
permission.** Layout fixes found in the production review of 2.9.0.

Fixed
- General Settings: the switches Loading photos, Proof of delivery and Install as a phone app had their help text
  beside a squeezed label; the help text is now below the switch, as for the other switches.
- Dialogs (Save as template, Record delivery, Outbound loading): the red required mark (*) sat on its own line under
  the field name; it now follows the name.

## 2.9.0

MINOR release. Package: `2.8.3 → 2.9.0`. **One migration (`031_print_templates_pod.sql`), two new permissions
(`shipments.templates`, `shipments.pod`), two new licence modules (`pod`, `api`).** Every new feature except the print
mode for new installations is off until an administrator switches it on.

New
- **CMR on plain A4** (Page setup › CMR paper): prints the complete consignment note, one page per copy, each with a
  coloured copy mark (1 sender red, 2 consignee blue, 3 carrier green, 4 file copy black; number of copies from Page
  setup). Pre-printed forms stay the default for existing installations; new installations start on plain A4.
- **Reprint one copy** from the print page, and **several CMRs in one PDF** ("Print CMRs on this page" on Shipments,
  at most 50 shipments).
- **Duplicate a shipment** and **shipment templates** (save a shipment as a template, start a New CMR from it;
  permission `shipments.templates`, granted to Operator).
- **Seal number** at loading (scan screen and Outbound), shown on the shipment page, in the API and, when Page setup ›
  Print the seal number is ticked, in box 18 of CMRs printed after loading.
- **Loading photos** (General Settings, off by default): up to 5 photos per shipment at loading or later on the shipment
  page (JPEG, PNG or WebP, max 8 MB each).
- **Proof of delivery** (licence module `pod`, General Settings, off by default): a QR code in box 19 of the CMR opens a
  public page where the receiver confirms delivered / delivered with reservations / refused, with name, remarks,
  signature and up to 5 photos (one answer per shipment, link signed with HMAC). The office can record a delivery and
  attach a signed CMR or other document (permission `shipments.pod`, granted to Operator). Delivery status on the
  shipment list and page, proof of delivery PDF, optional notification e-mail, webhooks `shipment.delivered` and
  `shipment.refused`. Records, signatures and photos are deleted after 2 years by the daily housekeeping run.
- **Install as a phone app** (General Settings, off by default): web app manifest and a service worker that keeps only
  styles and scripts; shipment data is never stored on the device; offline notice page.
- **CSV exports that open in Excel**: UTF-8 with BOM and a separator setting (comma or semicolon) for the Shipments and
  Analytics exports.

Changed
- The integration API needs the licence module `api` (in addition to the switch in General Settings › API). The API
  answer has `seal_number`, `delivery_status` and `delivered_at`.
- Licence modules `pod` and `api` are known to fnCtrl (fnAdmin 1.5.5 issues them). A licence that names a module the
  installed version does not know is still refused, so issue these modules only after 2.9.0 is installed.

Database (`031_print_templates_pod.sql`, additive)
- Tables `shipment_templates`, `shipment_files`, `shipment_pod`; columns `shipments.seal_number`,
  `shipments.delivery_status`, `shipments.delivered_at`. The two new permissions need no rows: their defaults
  (Operator yes, Viewer no) come from the permission catalogue, like the other shipment permissions.

Tests
- `tests/v290_print_mode_test.php` (print mode, copy marks, multi-CMR, JPEG colour spaces) and
  `tests/v290_mariadb_test.php` (templates, seal, photos, proof of delivery, licence modules against real MariaDB).
- Checked in the real application with a browser: duplicate, templates, seal and photo at loading, receiver page on a
  phone viewport with signature and photo, office record, proof of delivery PDF, CMR with QR and copy marks, multi-CMR
  PDF, service worker registration.

## 2.8.3

PATCH release. Packages: `2.8.1 → 2.8.3` (recommended; skip 2.8.2) and `2.8.2 → 2.8.3`. **No migration, no new
permission.**

Fixed
- **Every page answered HTTP 500 in 2.8.2** (only the sign-in page opened): `public/index.php` called `to_str()` before
  `app/core/bootstrap.php` had loaded `app/core/typed.php`. The front controller now loads `typed.php` first. The test
  harnesses load the core before the front controller, which is why the test suite and CI did not see it.
- PHP warnings "Undefined array key" (for example `online` on every page for an administrator during the trial):
  2.8.2 had moved some optional array keys inside a typed accessor, out of the protection of `empty()`, `isset()` or
  `??`. Those 39 places now pass `?? null` to the accessor, which gives back the 2.8.1 behaviour exactly.

Tests
- `tests/v283_entry_points_test.php`: every `public/*.php` and `bin/*.php` loads the typed accessors before its first
  call, and `public/index.php` is started in a fresh PHP process without any test bootstrap.

## 2.8.2

PATCH release. Package: `2.8.1 → 2.8.2`. **No migration, no new permission, no behaviour change.**

Changed (internal)
- Static analysis raised from PHPStan level 8 to **level 9** (`phpstan.neon`): 2,434 findings fixed, 0 left. Values
  read from `mixed` sources (database rows, `$_POST`/`$_GET`, decoded JSON, `CONFIG`, settings) now go through typed
  accessors in `app/core/typed.php` (`to_str()`, `to_int()`, `to_float()`, `to_arr()`, their `*_or_null()` variants,
  `to_str_list()`, `to_int_list()`, `config_value()`, `fetch_rows()`). For scalars and `null` each accessor returns
  exactly what the matching cast returned before; arrays and objects become an empty value instead of a PHP warning.
- Array shapes documented on the functions that return them (permission catalogue, customer normalisation, CMR
  calibration, pallet scan state, report summaries, correction diff, update rollback plan).
- `settings_cache_put()` replaces direct writes to the nested settings cache; `flash()` and the role permission cache
  build their lists locally before storing them.
- Every changed file was compared with 2.8.1 as a syntax tree (casts and accessors normalised away): the only
  differences are the intended ones listed above.

Tests
- Source-text tests updated for the new accessor calls; updater tests copy `app/core/typed.php` into their temporary
  installation.

## 2.8.1

PATCH release. Package: `2.8.0 → 2.8.1`. **No migration, no new permission.**

Fixed
- E-mail: line endings in the message text were written as CR CR LF instead of CRLF (`mail_build()` normalised them
  with a list `str_replace`, which processed each pair in turn). Every e-mail (test message, password reset,
  invitation, Email CMR) had an extra carriage return on each line; spam filters can score such a body as malformed.
  The text is now normalised in one pass with `preg_replace('/\r\n|\r|\n/', "\r\n", …)`.

Tests
- `tests/v280_mail_test.php`: CRLF, lone LF and lone CR each become exactly one CRLF.

## 2.8.0

MINOR release. Package: `2.7.2 → 2.8.0`. **One migration (`030_email_and_api.sql`), one new permission
(`shipments.email`).** Outgoing e-mail and the integration API. Both are off until an administrator switches them on.

New
- General Settings › **Email**: SMTP server (STARTTLS, SSL/TLS or none; AUTH PLAIN or LOGIN), sender, reply-to, a test
  message, and one switch per feature. The SMTP password is stored encrypted and never shown again.
- **Forgot password?** on the sign-in page (when switched on): a one-time link by e-mail, valid 30 minutes. At most 3
  requests per user and 10 per IP address per hour; the answer never says whether an account exists. Setting the
  password signs out the user's other sessions and forgets their trusted devices.
- Users: an **e-mail address** per user, and **invitation by e-mail** for new users (they set their own password with a
  link valid 72 hours).
- Shipment detail: **Email CMR** sends the CMR as a PDF with the full form (ready for plain paper) to up to 5
  addresses, suggesting the customer's e-mail and, on request, the carrier's. Optional blind copy to the sender.
  Recorded in History. New permission `shipments.email` (depends on `shipments.print`), denied for every role except
  Admin.
- Customers: optional **e-mail address**.
- **Integration API** (`docs/API.md`): `POST /api/v1/shipments` (with `Idempotency-Key`), `GET` one or a list
  (`updated_since`), `cancel`, `cmr.pdf` and `ping`. Bearer tokens with scopes `shipments:write` and `shipments:read`,
  created in General Settings › **API**, shown once and stored as SHA-256; expiry and revocation. HTTPS only, 60
  requests per minute per token, errors as RFC 9457 problem details.
- **Incoming orders**: shipments sent by the API wait there until an operator opens them in New CMR ("Check and
  print") and saves; that creates the shipment and links the order. "Reject" sends a reason back.
- **Webhook**: signed (HMAC-SHA256) status updates for received, printed, corrected, loaded, loading undone, cancelled
  and rejected, with retries for about a day; `bin/fncontrol-housekeeping.php --webhooks` sends the retries.
- `MiniPDF::bytes()` and `cmr_pdf_bytes()`: the CMR as a string, with the full form drawn (`cmr_pdf_document()`).

Notes
- The API shows only shipments that came in through it, and sends webhooks only for those.
- The webhook address must be a public HTTPS server; private and reserved networks are refused.
- The API is not yet a separate licence module.

## 2.7.2

PATCH release. Package: `2.7.1 → 2.7.2`. **No migration, no new permission.** Country names and the SH number on the
CMR.

Fixed
- Countries are always the full English name on the CMR and the pallet label: an abbreviation or a name in another
  language ("NL", "D", "UK", "Holanda", "Duitsland") prints as "The Netherlands", "Germany", "United Kingdom". The
  Netherlands is always "The Netherlands". This covers boxes 1, 2, 3, 4, 16 and 22, the label address line, the New CMR
  preview and reprints of older shipments.
- CMR box 4 (place of taking over) printed a fixed "The Netherlands". It now prints the sender country
  (Settings › Company).
- An unknown country name got the ISO code of its first two letters ("Reino Unido" → RE, Réunion; "Verenigd
  Koninkrijk" → VE, Venezuela). The code now comes from the country table, or stays empty. The big code on the pallet
  label uses the same lookup.
- The online customer check wrote "Netherlands" without "The"; it now uses the same table.
- The CMR always cut the first two letters of the SH number (for forms with "NL" pre-printed), so another prefix was
  printed wrong ("ANT2612M0042" → "T2612M0042").

New
- Country table `app/data/countries.php`: the 249 ISO 3166-1 countries plus Kosovo (XK), each with its printed English
  name and the spellings fnCtrl recognises: ISO alpha-2 and alpha-3 codes, English, Dutch and Portuguese (Brazil and
  Portugal) names from Unicode CLDR, international vehicle registration signs (D, F, CH, IRL…), EU VAT prefixes (EL,
  XI) and common forms (UK, USA, UAE, Holland). Matching ignores case, accents, punctuation and a leading article.
- Country fields (New CMR, Customers, Carriers, Settings, first-access wizard): an abbreviation is replaced by the full
  English name when the field is left, and on save. Screens still show the country in the user's language.
- Page setup › **SH prefix pre-printed on the form** (`cmr_sh_preprinted_prefix`, 0–4 letters). A number that starts
  with exactly that prefix is printed without it, beside the pre-printed letters; any other number is printed in full.
  Installations from before 2.7.2 behave as "NL" until the setting is saved; new installations start empty (full
  number).
- `bin/fncontrol-country-check.php`: read-only report of stored countries that differ from the table; `--apply`
  corrects customers, carriers and the sender country (History). Printed shipments are listed, never changed.

Tests
- `tests/v272_country_names_test.php`: table size, no spelling shared by two countries, every printed name printable
  by the PDF font, abbreviations in three languages, stored-code rules, SH printing and the Page setup validation.

## 2.7.1

PATCH release. Package: `2.7.0 → 2.7.1`. **No migration, no new permission.** Completes the 2.7.0 update offer: the
installation now shows the update entitlement the supplier already controls in fnAdmin.

Improved
- Licence page: new row **Updates: Included / Not included**, from the online licence check. fnAdmin 1.5.4 and later
  send it as `info.updates` (true/false) in the signed status answer; with an older fnAdmin the row is not shown.
- System update: when nothing is offered, the text now says why. Updates included: "Your licence includes updates.
  2.7.1 is the latest version available for this installation…". Not included: "Your licence does not include
  updates…". Unknown (no check answer yet, older fnAdmin): the 2.7.0 text.
- `update_online_entitlement()` in `app/core/update_online.php`: uses the flag only when the stored check details
  belong to the installed licence.

Tests
- Contract fixture `tests/contract/status-v1.json` regenerated by fnAdmin 1.5.4 (adds `info.updates`).
- `tests/v270_contract_test.php`: flag read, cleaned (only true/false kept) and bound to the installed licence.
- `tests/admin_view_action_test.php`: System update text for "included" and "not included".

## 2.7.0

MINOR release. Package: `2.6.0 → 2.7.0`. **No migration, no new permission.** New feature (updates offered by the
licence server), so MINOR (`docs/VERSIONING_POLICY.md` §2 question 1). The update package format, its signing and the
licence protocol are unchanged: the offer was already part of fnAdmin's signed status answer (fnAdmin 1.5), fnCtrl
only reads it now.

New
- System update: when the supplier's fnAdmin offers a signed package for exactly the running version, the page shows
  "Update available: 2.7.0 → x.y.z" with the release notes and **Download and check**. The package is downloaded from
  `https://licence.fnsolutions.online/api/update-download.php` (fixed in `app/core/product.php`) with the same proof as
  the licence check (licence number + installation hash), must match the offered SHA-256, and then goes through exactly
  the same checks as an uploaded package (update keys, manifest, base files). It is applied only after the admin's
  password and confirmation, as before. Uploading a package by hand still works.
- The offer is kept in the setting `update_offer` by the licence check and is cleared when fnAdmin no longer offers
  one. An offer for another version, or from an answer that is not "active", is ignored. fnAdmin's "includes updates"
  switch now decides whether an installation is offered and may download updates.
- `app/core/update_online.php`: offer, download (64 MB limit, HTTPS, no redirects, existing files never overwritten)
  and error messages (no connection, not entitled, not found, busy, checksum mismatch).

Tests
- `tests/v270_contract_test.php` and `tests/contract/`: fixtures produced by fnAdmin (licence, signed status answer
  with an update offer, signed manifest; public test-only keys) and by the fnCtrl Installer (answers file, `--json`
  result), verified with fnCtrl's own code. fnAdmin and the Installer keep identical copies and test that they still
  produce them, so a format change on any side fails a test.

Docs
- `docs/RELEASE_COMPATIBILITY.md`: environment table and branch status brought up to date (2.7.0, PHP 8.3+ with 8.5
  in production, MariaDB 11.8).

## 2.6.0

MINOR release. Package: `2.5.0 → 2.6.0`. **No migration, no new permission.** Engineering remediation from the
2026-12-07 audit, plus one new optional setting (the reason this is MINOR and not PATCH, `docs/VERSIONING_POLICY.md`
§2 question 1). The update changes no stored data and writes no new settings row.

Version: stays **2.6.0** after the readiness work. 2.6.0 was never published (no tag, not merged), so further
changes accumulate under it (`docs/VERSIONING_POLICY.md` §2a). Nothing in it is MAJOR: no migration, no removed
feature that was reachable, no change to the update package format, signing or licence protocol (§9–§10); the
response change for a sessionless POST (D-2) is compatible for browsers and for the app's own scripts.

New setting
- Page setup: **Default goods description** (`cmr_default_goods`, max 200 characters) used when a New CMR leaves the
  goods empty. Without the setting the previous text "Computer Parts" is kept, so existing printouts do not change.

Security
- SEC-01: one central CSRF check for every POST through `public/index.php` (before any endpoint or view runs); the
  per-view checks stay as a second line.
- SEC-02: the CSRF token is rotated after the second factor (`totp_complete_login()`), together with the session id.
- SEC-03: page-setup values are range-checked (`page_setup_cmr_values()`: copies 1–4, scale 0.5–2.0, offsets
  ±50 mm, place of issue ≤ 80 characters); a bad value is refused with a message.
- SEC-04: customer search escapes `%`/`_` (`sql_like_contains()`, `ESCAPE '!'`, independent of `sql_mode`) and is
  limited to 100 characters; the same helper is used by the History user filter.
- SEC-05 (decision, no change): `app_secret` stays in the database; moving it is not worth the migration risk
  while backups are encrypted. SEC-06 (decision, no change): `public/image.php` stays public, with its SVG sandbox.
  See `release/production/SECURITY.md`.

Database and locking
- DB-01: named locks (`GET_LOCK`) are scoped to the database (`<schema>.<name>`, a 16-character hash when longer than
  64 characters), so two installations on one MariaDB server no longer wait on each other. `db_named_lock()` /
  `db_named_unlock()` (`app/core/locks.php`) release only what was actually obtained and report a failure instead of
  proceeding. **Rolling update:** while the newest file change time (ctime) of `VERSION` and `app/core/*.php` is less
  than 24 hours old, the old unscoped name is taken as well, so a request still running 2.5.0 code and one running
  2.6.0 do not write at the same time. The window follows the files, not a database row, so a rollback followed by a
  re-upgrade, however much later, opens it again (readiness finding D-1).
- DB-02 (decision): no history retention. `history` stays append-only (its triggers refuse `DELETE`, verified on
  MariaDB by the integration test); growth is handled by index-friendly date ranges and pagination. A retention period
  would need a migration that changes the triggers and an owner decision (`docs/ARCHITECTURE.md`).
- DB-03 (decision): history keeps the login text; no `user_id` migration.

Fixes
- BUG-01: the avatar initial of a name starting with an accented letter showed "�" (byte cut); now the first
  character.
- BUG-02: the History date filter used UTC days; it now uses local days (`local_day_range_utc()`, DST-safe) with
  an index-friendly range instead of `DATE(ts)`. Invalid dates are ignored.
- BUG-03: the carriers CSV import stopped silently at the first row with a wrong column count; such rows are now
  skipped and listed by line number.
- OBS-01: errors caught by the page handler and by `user_error_message()` are recorded in the error summary sent to
  fnAdmin.
- CQ-03/CQ-04: the history text of a correction is in English ("Customer updated (correction of SH …)"); older
  entries are still shown as stored.

Requests and performance (fewer queries per request; no timing claims were measured)
- RX-01 session/licence gates run once per request; RX-02 session limits read through `setting()`; RX-03 language
  file loaded once; RX-04 login-attempt cleanup only in the daily housekeeping; RX-05 CSV export writes rows as fetched and
  skips the page count; RX-06 dashboard counts in two queries; RX-07 roles and role permissions cached per
  request; RX-08 licence online check returns before verifying when its TTL has not passed; RX-09 customer lookup
  on the New CMR is debounced and aborts the previous request.

Code structure (no framework)
- ARC-04/DUP-07: one route table (`app/core/routes.php`) used by the front controller and the navigation;
  endpoints moved to `app/core/endpoints.php`; `public/index.php` reduced to dispatch.
- ARC-01: domain functions check permissions with `domain_require()` (exception, no redirect), so they also work
  from CLI and tests. ARC-03: `shipment_save()` returns `sh`, `customer_created`, `correction_kind`
  (`save_shipment()` remains as a wrapper). CQ-02: the save is split into smaller functions and reads the current
  shipment once.
- DUP-01..10: one locked-transaction helper (`shipment_write_locked()`), one loading-request parser, one session
  registration, one raw history insert, one CSV formula guard (`csv_safe_cell()`), one session-limit function, one
  JS HTML escape (`window.fnEscapeHtml`), one default-goods function.
- Dead code removed: unreachable legacy print renderers and stale routes in `index.php`, `history_display_details()`,
  `sh_from_crn()`, `customer_csv_safe()`/`customer_csv_unescape()`, three unused Inter font weights (516 KB), 53
  unused translation keys (16 of them defined twice).

Tests and tooling
- `tests/front_controller_behaviour_test.php` drives `public/index.php` through PHP's built-in server
  (`tests/support/probe_router.php`): routing, permissions, CSRF and every endpoint. Source-text checks replaced by
  behavioural checks where the behaviour is now tested (`tests/engineering_remediation*_test.php`).
- `tests/mariadb_integration_test.php` (TST-02) runs against a real MariaDB with one process per connection: lock
  exclusion and release, other schema independent, rolling-update window, create, parallel same-token
  idempotency, parallel numbering, rollback, correction, scanning replay, loading, revert, batch, cancel, migration
  idempotency, append-only history and housekeeping. CI starts a MariaDB 11.8 service and requires the test (`FN_REQUIRE_TOOLS=phpstan,mariadb`).
- `tests/static_resources_test.php`: translation keys exist, en/pt/nl parity and placeholders, CSS classes styled.
- CQ-01: the whole tree is formatted with PHP-CS-Fixer (PSR-12, `.php-cs-fixer.dist.php`) and Prettier (own
  JavaScript and JSON; CSS excluded, its layout is pinned by the theme fixtures). The CI `format` job is **blocking**.
  The formatting commit is listed in `.git-blame-ignore-revs`.
- TST-01: source-text checks no longer depend on code layout (`tests/_source_match.php`: `src_has()`, `src_pos()`,
  `src_function()`, `src_code_regex()`); several checks became behavioural (loaded language arrays, the reference
  inference run in Node). No test was deleted.
- PHPStan **level 8**, clean (`phpstan.neon`, paths include `app/pages` and `app/actions`). Calls that can return
  `false`/`null` go through typed wrappers in `app/core/typed.php`. Level 9 (~2,200 findings, mostly `mixed`) is not
  planned.
- Security tooling in CI, both blocking: Semgrep (`p/php`, `p/javascript` and the project rules in
  `.semgrep/fnctrl.yml`, with a rule test fixture) and gitleaks 8.30.0 (pinned by SHA-256; working tree and full git
  history; `.gitleaks.toml` allows only test-only credentials under `tests/`).

Readiness fixes (independent readiness review of this release, 2026-12-07)
- D-1: the rolling-update lock window follows file change time (see DB-01), no longer a settings row that a rollback
  left behind.
- D-2: a POST without a signed-in session goes to the sign-in page (browser) or gets `401` JSON (fetch), instead of
  `419`; a signed-in user with a missing or wrong token still gets `419`.
- D-3: the CSV export comment and documentation no longer claim unbuffered streaming (pdo_mysql buffers results).
- D-4: `UPGRADE.md` no longer claims the update is safe with requests running; maintenance mode is required.
- A file rollback now restores the integrity baseline of the restored version (`CHECKSUMS-<from>.sha256`), so the
  Integrity page does not report every file as modified after a rollback.

Page structure and CSS
- ARC-02: page POST handling moved out of the views. A page route can have `app/pages/<route>.php` (shared setup),
  `app/actions/<route>.php` (POST handler, ends the request) and `app/views/<route>.php` (rendering);
  `fn_page_files()` returns the files to run for a method. 16 routes split.
- DC-06: 60 unused CSS rules and the two colour tokens only they used removed; the theme reference fixture is
  regenerated by `tests/tools/regenerate_theme_reference.php`. Screenshot comparison before/after: no visible change.

Accessibility (axe-core 4.14, WCAG 2.2 A/AA rules, 23 pages × 3 widths × light/dark: 0 violations after the fixes)
- The language menu's accessible name includes its visible text; Page setup tabs are links in a labelled `nav` with
  `aria-current`; every Customers review row checkbox has a name; the update history table scrolls with the keyboard;
  the "Pending" pill on the shipment detail meets 4.5:1; links inside notices and the calibration steps are
  underlined.

UI/UX audit (33 pages × 390/430/768/1024/1280/1440 px × light/dark = 396 renders; axe-core 0 violations;
keyboard and interaction checks; no redesign, same palette, type and components)
- Tables (Customers, Carriers, Users, History, Check customers) no longer scroll inside their card at 1024–1280 px,
  which hid the Actions column: the shared `.grid` minimum width is now `min(980px, 100%)`. Column widths adjusted
  so the Customers status pill, Users actions and Shipments quantity/date stay inside their cells.
- Outbound: the Start button wraps instead of being cut at 1280 px; carrier names wrap instead of an ellipsis at
  900–1279 px; the search field uses the full width on phones.
- Check customers: the "Customer ID" header no longer overlaps "Type"; merge buttons wrap inside the column;
  phone cards show field labels.
- Settings tabs on phones scroll as one line and the active tab is scrolled into view.
- Collapsed sidebar (900–1100 px): the avatar keeps its round shape; main navigation links have an accessible name.
- Tablet (761–899 px) dark theme: the product name in the top bar is visible again.
- Escape and a tap outside close the phone "More" sheet and the language menu; focus returns to their button.
- Language links are named "EN – English" (visible text first); the "← Settings" link on References is a button
  with a 24 px+ target; "＋" shows only on "Add" panel titles, not on "Edit"; search quotes are consistent.

## 2.5.0

MINOR release. Package: `2.4.1 → 2.5.0`. **No migration, no new permission.** A new customer check on the New CMR,
asked for after an operator typed a customer entirely in lower case.
- Letter case is standardized with the other customer data (`customer_normalize()`): a field typed entirely in lower
  case is put in title case ("acme gmbh" → "Acme GmbH", "bergen op zoom" → "Bergen op Zoom", "'s-hertogenbosch" →
  "'s-Hertogenbosch"); street, city and country typed entirely in capitals too. A company name in capitals ("IKEA")
  and anything typed in mixed case are kept, apart from legal forms at the end of the name, which always get their
  usual spelling (GmbH, B.V., S.r.l., Sp. z o.o., Lda, AB …). Postcodes with a digit and VAT numbers in capitals; the
  VAT number without spaces, dots or dashes. Controlled by the existing "Normalize customer data automatically"
  setting.
- New CMR: when the operator leaves a customer field, the typed details are compared field by field with the saved
  customers (`api-customer-match`, database only). The same customer (identity key) fills in the saved, standardized
  details, with Undo. A typing error in a saved customer's name or street (same country, same postcode, same house
  number, name ≥ 85 % and street ≥ 80 % alike: `customer_typo_match()`) is corrected automatically from the saved
  customer, also with Undo, and the save reuses that customer unless Undo was used. Anything else that is only
  similar (another house number or postcode, another branch of the same company) is shown side by side with
  "Use saved customer" / "Keep as typed" and never applied on its own. A new customer is shown in its standardized
  form.
- On save, a reused customer prints its saved, standardized details instead of this time's spelling
  (`shipment_use_saved_customer()`); a saved record that was never standardized is standardized then, with a History
  entry.
- The online address and VAT check no longer runs when the New CMR is saved. The page asks for it in the background
  (`api-customer-verify`, session released first) once company, street, postcode/city and country are filled in,
  and shows "The address check suggests…" with "Use suggestion". Results are kept for 30 days per address in
  `storage/verification/cache/`, so the same address is not looked up twice; the save only reads that cache (a
  suggestion that was taken marks the customer verified, one that was not is saved as typed). The review screen on
  save ("typed / found") is gone, and saving no longer waits up to 10–15 seconds for the map and VAT services.
- Customers: "Standardize saved customers" previews every change for the existing records (before / after per
  field) and applies them in one go; a customer edited in between is skipped. Each change is a History entry.
- `tests/v250_customer_check_test.php`; tests that pinned the old review screen updated.

## 2.4.1

PATCH release. Package: `2.4.0 → 2.4.1` (and `2.3.0 → 2.4.1` for an installation that skipped 2.4.0). **No
migration, no new permission.**
- Customers and Carriers: the "⋯" row menu was cut off by the table's scroll box on the last rows (with a single
  search result only a thin strip showed). The open menu is now placed in the viewport (`public/assets/app.js`),
  opens upwards when there is no room below, and closes on scroll, resize, Escape, a click outside, or when another
  menu opens. On phone cards, where the button sits on the left, the menu starts at the button's left edge instead
  of running off the screen.
- Activate / Deactivate of a customer or carrier posts the wanted state: a double click or an old browser tab used to
  flip it back (`active=1-active`). The message now says what happened ("Customer … deactivated.") instead of
  "Carrier data saved.", and the audit entry is written only when the state really changed.
- System health, the shipment details tables and the Dashboard chart data no longer scroll sideways on laptops and
  tablets (701–1300 px): the global table minimum width of 980 px hid their last column ("What to do", "PO") behind a
  scrollbar. One CSS rule before the DM-2 block; reference fixture and both pinned hashes updated.
- Found in a browser sweep of 23 screens at five screen sizes (light and dark theme) and the main flows (New CMR,
  correction, pallet scan and loading, carriers, CSV exports, Portuguese and Dutch); no PHP or console errors.
- `tests/v241_row_menu_test.php`.

## 2.4.0

MINOR release. Package: `2.3.0 → 2.4.0`. **No migration, no new permission.** Contents: the fixes from the 2.3.0
bug/UX review, the error notice for the supplier (shown in fnAdmin 1.5.1), installer support for the separate
**fnCtrl Installer** panel (repository `fnCtrl_Installer`), dead-code removal and PHPStan level 6. The package deletes
`app/core/migration_journal.php`, `tests/v161_migration_journal_test.php`, `tests/browser-legacy/*` and
`public/assets/img/apple-touch-icon.png`.

### Installer
- `bin/fncontrol-install.php --answers=<file>` reads every answer from a JSON file (`fnctrl-install-answers`, version
  1): database, site address, time zone, language, first admin (login, name, **chosen password**, must-change flag),
  administrator 2FA policy, **preset installation code**, company details (sender, address, shipment number prefix,
  place of issue) and an optional **licence**. The file must belong to the site user and be readable by that user only
  (0600); it is deleted as soon as it is read, also when it is refused.
- With sender and place of issue given, the first-access wizard is skipped.
- A preset installation code lets the licence be issued in fnAdmin before the installation exists. A licence that
  does not fit is reported and the installation starts in the trial; it never stops the installation.
- `--json` prints one JSON object per line (checks, steps, result) for the panel. A chosen password is never printed;
  a generated temporary password is still shown once and must still be changed at first sign-in.
- Without `--answers` the installer behaves exactly as before.
- `tests/v240_install_answers_test.php` (43 checks).

### Error notice for the supplier
- Every request that ends in the "temporarily unavailable" response (uncaught exception, fatal error, database
  outage) is counted in `storage/logs/error-summary.json` (total since installation, time and a short description of
  the last one). The file, not the database, so a database outage is counted too.
- The online licence check sends this summary to fnAdmin, which shows a notice when an installation's total grows.
  The description is scrubbed before it leaves the server: paths, quoted values, e-mail addresses and numbers of 5 or
  more digits are replaced. Full detail stays in the PHP error log.
- System health shows a new line "Unexpected errors" (amber when there was one in the last 24 hours).
- `tests/v240_error_report_test.php`.

### Fixes from the 2.3.0 review
No migration, no new permission.
- **Customer review (H1).** A "Review customer suggestions" card left without a choice is tied to its own form (the
  correction of one SH, or one New CMR). It is dropped when another form loads and is never shown on, or applied to,
  another shipment. A choice posted from another form is refused and nothing is saved. Normal saves are no longer
  skipped while an old card is parked.
- **Spaced postcodes (H2).** Postcodes that contain a space (SE, CZ, SK, GR "111 51", GB "SW1A 1AA", CA "K1A 0B1",
  IE "D02 X285", NL "1011 AB") are recognised by the country's pattern and no longer cut in two, so the CMR address
  (box 2) is right and no false "postcode invalid" review items are created. Addresses saved wrongly before stay as
  they are until they are corrected.
- **SH prefix (M1).** General Settings applies the first-access wizard's rule (1 to 4 letters, stored in upper case).
- **Logins (M2, M3).** A login that another user has, or that the audit trail still records (a deleted user, or a
  login renamed away), cannot be given to a user; the admin sees "This login is already in use" or "This login stays
  reserved" instead of a generic error.
- **Names instead of logins.** History and the shipment history show the person's name (the login on hover). The
  History user filter also matches (part of) a name.
- **Required address (M4).** Street and postcode/city are marked required on New CMR, as the server already demands.
- **Length checks (L1).** Loading notes (500), truck plate (40), actual carrier (150), cancel and revert reasons
  (500) and user display name (120) get a field message instead of a generic error.
- **Verification status (L2).** A customer's verified date and source are set by the server only, never from the
  request.
- **Settings history (L3).** Each General Settings change is logged under its own kind with the setting's name; the
  online-verification box is not saved as off while it is disabled.
- **Layout (L4, L5).** Status pills no longer break inside the word; the Outbound refresh buttons wrap on phones.
- **Singular counts (L6).** "1 item open", "1 day ago" and 15 similar texts in EN, PT and NL.
- **New CMR preview (L7).** In sequential mode the SH preview says "Enter a reference" until one is typed.
- **CMR created history (L8).** A creation lists the values only; an empty quantity shows "—".
- **Carriers CSV (L9).** Import removes the export's formula guard (apostrophe before "+31…"), like customers.
- **Query parameters (L10).** An array query parameter (`?q[]=x`) is dropped once in bootstrap instead of raising
  warnings in the views.
- `tests/v240_review_fixes_test.php`.

### Code clean-up
No change in behaviour.
- Removed code that nothing calls: `app/core/migration_journal.php` (696 lines, written in 1.6.1 for steps that were
  never built; only its own test loaded it) and nine unused functions (`local_now`, `local_day_utc_bounds`,
  `norm_crn`, `e`, `history_system_event_types`, `customer_quality_known_city_suggestion`,
  `customer_save_verification_fields`, `update_signing_public_key`, `FnPdf::imageJpeg`). The update package deletes
  the file on existing installations.
- Release markers ("v2.3.0 (S2): ") removed from 237 PHP comments; the explanations stay. The history of each change
  is in git and this changelog.
- PHPStan raised from level 4 to level 6: level 5 had no findings; for level 6 the value types of the 190 array
  parameters, return values and properties are documented (`array<mixed>` where the shape varies). No code change.

### Repository clean-up
- Removed the eight retired Chromium tests in `tests/browser-legacy/` (and their README). They never ran in CI and
  tested markup that 2.3.0 no longer has; they remain available in the git history (2.3.0, `57856b6`).
- Removed `public/assets/img/apple-touch-icon.png`, an older icon that nothing references (pages use
  `public/assets/img/brand/apple-touch-icon.png`). The next update package must list both removals as deletions.
- README: product name updated to fnCtrl; the Tests section now describes what CI actually runs.

## 2.3.0

MINOR release. Package: `2.2.3 → 2.3.0`. **One migration (`029_security_hardening.sql`), one new permission
(`loading.manual_entry`, granted wherever `loading.confirm` is granted today).** Scope approved by Felipe on
2026-12-04: full interface translation, the 2.2.3 improvement analysis (V1–V5, U1–U6, S1–S3, C1–C4, M1–M5), the rest
of the 2.2.2 audit (bugs 8–9, D3–D5, D7–D11, navigation suggestions) and phases 2–3 of the 2.2.2 security review.
CMR and pallet labels stay in English by design (international document). Text typed by users is not translated.

### Language
- **History in the selected language.** One event registry (`app/core/history_text.php`) gives every event a
  translated label and category; stored English details (and legacy Portuguese ones) are rebuilt from a template
  catalogue in the reader's language, and before/after values are translated. Used by History, the shipment page and
  search. Stored rows are never rewritten (history stays append-only, in English).
- The History event filter is a translated list instead of free English text.
- Hard-coded English exceptions, flash messages, JSON errors and plain error pages moved to the language files.
  Internal errors (`FnInternalError`, `InvalidArgumentException`) are logged with a reference and never shown raw.
- Scripts read their texts from a per-page catalogue (`#fn-i18n`, a JSON block the CSP allows).
- Countries are shown in the user's language from the ISO code on screens (documents keep the stored text).
- The search page heading names the query (U4). The licence page explains the host-mismatch marker.
- `tests/v230_i18n_test.php`: registry coverage, PT/NL rendering and a static guard against literal messages.

### Data quality
- **V1**: consignee street, postcode/city and country are required on the server; gross weight must be above zero
  and net weight not above gross weight.
- **V2**: one operating time zone (`app_timezone()`, from `config.php` `app.timezone`) instead of 24 hard-coded
  `Europe/Amsterdam`; the installer applies the chosen zone.
- **V3**: a CMR correction is refused when someone else changed the shipment after the form was opened (expected
  revision and last change).
- **V4**: length limits that match the database columns, so long values give a message instead of a database error.
- **V5**: an invalid date in the Shipments filter is ignored instead of causing an error page.

### Layout and navigation
- **D3/U1**: compact cards from 600 px (Shipments up to 1100 px, Outbound 600–899 px, Customers and Carriers two per
  row). **D5**: revision beside the SH; card actions left-aligned.
- **D4**: on phones the theme switch is in the More sheet, so the search keeps the full top bar.
- **D7**: cancelling from the shipment page uses the same confirmation dialog as the list.
- **D8**: pallet status reads Scanned / Not scanned; the scanner is shown by display name.
- **D9**: Users page lists users first; "Recent failed sign-in attempts". **D10/D11**: top actions stay right;
  sidebar buttons keep their ghost style; the password key has a label.
- **U2**: Outbound shows the 300 oldest pending shipments with a search field and a count note (it used to render and
  refresh every pending shipment).
- **U3**: after signing in (and 2FA) the user returns to the page they asked for (validated, same-site only).
- **U5**: History filters fold away on phones. **U6**: missing labels on Outbound checkboxes and the Analytics filter
  name.
- **Shipment page as a hub**: *Scan pallets* (with `loading.confirm`) and *Revert loading* (reason required, logged as
  "Loading reverted"; the function existed since 1.x but had no screen). The print page offers *Next: scan pallets*.
  The shipment page still never confirms a loading by itself.
- **Search** opens the shipment of an exact pallet code.
- Audit **bug 8**: admins see that 2FA is required for them; "server terminal" instead of "VM terminal".

### Operations
- **M1**: "Overdue" starts after a configurable number of days (General Settings → System, default 2); the Dashboard
  shows the real count and links to a new Shipments filter.
- **M2**: General Settings → **System health**: PHP, pending migrations, licence cron, housekeeping, latest backup and
  its encryption, free disk space, storage permissions and sodium, each with what to do.
- **M3**: `health.php` answers `{"status":"ok"}` (200) or `{"status":"unavailable"}` (503) for uptime monitors. It
  starts no session and reveals no version.
- **M4**: optional `bin/fncontrol-backup.php` for a daily `cmr-scheduled-*` backup (encrypted and pruned like the
  others). The hosting panel backups remain the main copy.
- **M5**: Analytics shows the median and average time from CMR print to loading and the share loaded within 24 hours.

### Security (2.2.2 review, phases 2 and 3)
- **F-04**: `CF-Connecting-IP` is used only in Cloudflare mode (General Settings → System). Migration 029 keeps it on
  for existing installations, so lockouts and audit addresses do not change on upgrade; new installations start with
  the direct address.
- **F-05**: backups can be encrypted to an offline X25519 key (`bin/fncontrol-backup-key.php`,
  `bin/fncontrol-backup-decrypt.php`; sealed box + XChaCha20-Poly1305 secretstream, truncation detected). Backups
  older than the retention (default 30 days) are removed, keeping the newest three. Download is POST, Admin role only,
  password confirmed, and logged.
- **F-07**: 10 wrong 2FA codes lock two-step verification for that user for 15 minutes (stored per user, not per
  session). `bin/fncontrol-2fa-reset.php` clears the lock.
- **F-08**: Argon2id (bcrypt cost 12 where Argon2id is missing); hashes are upgraded at the next sign-in; passwords
  are limited to 128 characters; the unknown-login dummy hash uses the current algorithm.
- **F-09**: new permission `loading.manual_entry` for typing a pallet code by hand (no signed label token),
  enforced on the server. Migration 029 grants it wherever `loading.confirm` is granted.
- **F-10**: while the licence cron runs, page requests no longer call the licence server.
- **F-12/S1**: the privacy statement matches what is stored (IP shortened at write, kept with the log), and names the
  licence data, legal basis, retention and a configurable supervisory authority.
- **F-14**: customer review and merge use an explicit Admin-role check.
- **F-15**: GitHub Actions pinned to commit SHAs; Dependabot keeps them (and PHPStan) current.
- **F-16**: `third_party.json` records every bundled library file with its SHA-256 (FPDF 1.9, PHP QR Code 1.1.4,
  jsQR 1.4.0 identical to npm, Inter); `bin/fncontrol-third-party.php` checks them in CI.
- **S2**: recent searches are kept per user and cleared at sign-out. **S3**: sessions unused for 2 days are removed.
- Audit **bug 9**: the dead label-test view and its orphan permission rows are removed.

### Engineering
- **C1**: PHPStan 2.3.7 (pinned) runs in CI and a missing analyser fails the run (`FN_REQUIRE_TOOLS`). Six findings
  fixed; one closure false positive ignored by identifier.
- **C2**: a CI job runs the current Chromium tests (`tests/browser-tests.txt`). Eight tests written for replaced
  screens, which already failed on 2.2.3, moved to `tests/browser-legacy/` with the reason for each.
- **C3**: user-visible messages come from the language files (see Language).
- **C4**: Portuguese code comments translated; `FnInternalError`, passwords, time zone and backup crypto in small
  files that load on their own.

## 2.2.3

Patch release, code only: **no migration, no new permission**. Package: `2.2.2 → 2.2.3`. Fixes from the 2.2.2
functional audit (bugs 1–7, design items D1, D2, D6) and phase 1 of the 2.2.2 security review (F-01, F-02, F-03,
F-06, F-11, F-13).

### Fixed
- **Temporary password page** (`require_login()`): with `must_change_pw=1`, the background endpoints
  (`session-status`, `keepalive`, `csrf-token`) are no longer redirected to the password page. Before, the session
  timer polled every second, received a 302, failed to parse it and stacked one more "Please change your temporary
  password" message per request.
- **History**: the dd-mm-yyyy formatting of `cmr_date` / `planned_pickup_date` moved from `history_mask_value()`
  (which had no `$key`, so every row logged an "undefined variable" warning since 2.2.0) to `history_value_text()`.
- **General Settings for custom roles**: the sidebar entry and the breadcrumb open the first tab the user may use
  (`admin_settings_entry_route()`: settings, System updates, Database, Integrity), and `?p=settings` redirects there
  for a user without `admin.settings`, instead of "Forbidden".
- **CSP**: the last inline `style="…"` attributes (Analytics saved-filter row and delete button, Outbound refresh bar)
  are CSS classes, so the browser no longer blocks them.
- **Analytics on phones**: the "By status" and group tables no longer inherit the 900px table minimum width; the
  counts are right-aligned and stay visible at 360–390px.
- **"Customer reused" history event**: stored in English (`Existing customer reused (#id)`) and shown translated;
  older Portuguese entries are translated too.
- **Actual truck plate** (`mark_loaded()`): trimmed, inner spaces collapsed and upper-cased, like the planned plates
  (`shipment_plate_normalize()`).

### Design
- **D1 Outbound batch bar**: no longer reserves an empty band above the list. It floats at the bottom of the window
  (out of the flow) only while shipments are selected, so rows still never move under the pointer.
- **D2 Outbound table**: the full table starts at 1280px (the 2.2.2 compact cards now cover 900–1279px, where the
  eight columns do not fit) and sizes its columns to their content. SH, pallets, quantity and planned pickup stay on
  one line, each CRN is unbreakable (a list wraps only between references), and customer and carrier names wrap at
  word boundaries instead of being cut off.
- **D6 Shipment detail**: standard gap between the KPI row and the details card; CMR and loading status shown as the
  list pills; gross weight as `3,645 kg` (`format_weight_compact()`) under "Gross weight".

### Security
- **F-01**: a non-admin user manager (`admin.users`) can no longer assign a role carrying any `admin.*` permission,
  nor edit, reset the password of, change the permissions of or delete another user who effectively holds one
  (`role_grants_admin_permission()`, `user_holds_admin_permission()`).
- **F-02**: changing your own password revokes all your other sessions and regenerates the session ID
  (`session_rotate_after_password_change()`).
- **F-03**: admin two-step verification fails closed: when it is required but the server cannot read its 2FA keys,
  an admin sign-in is refused (history event `Login refused`) instead of continuing with the password alone. Emergency
  opt-out for the server operator only: `'admin_2fa_fail_open' => true` under `app` in `config.php`. The "Require
  two-step verification for admins" setting can be changed only by an Admin, with their password; for other
  `admin.settings` holders it is read-only.
- **F-06**: unexpected errors (above all `PDOException`) are no longer shown to users; they are logged with a
  reference and the user sees a generic message with that reference (`user_error_message()`). Domain messages are
  unchanged. The Database and System update admin pages keep their detailed diagnostics.
- **F-11**: `public/image.php` sends `X-Content-Type-Options: nosniff`; replacing a system logo, label logo or CMR
  background deletes the previous file (`upload_setting_replace()`), so it is no longer served.
- **F-13**: an update package whose `manifest.json` declares more than 1 MB is refused before it is decompressed.

## 2.2.2

Patch release with one additive migration, `028_assign_responsible_permissions.sql`. Package: `2.2.1 → 2.2.2`.

### CMR correction
- The "Correction reason" field is removed (form, validation and server). A correction is now compared with the
  stored shipment before anything is written (`shipment_correction_diff()` in `app/core/shipments.php`):
  - **nothing changed**: refused with "No changes to save."; nothing is written;
  - **only the planned transport details** (planned pickup date, driver, truck plate, trailer plate, never printed):
    updated in place, revision and CMR date kept, no reprint; history event `Planned transport updated` with each
    field's old → new value;
  - **any printed field** (recipient, Amazon flag, pallets, cartons, weights, goods, instructions, planned carrier =
    CMR box 16, references) or the customer VAT number: full correction as before (revision + 1, CMR date = today);
    the `Correction` history details now list each changed field (old → new) instead of the reason.

### Permissions
- New `shipments.assign_responsible` ("Assign responsible user on new CMR", Shipments group, depends on
  `shipments.create`) and `loading.assign_responsible` ("Assign 'Loaded by' user", Loading group, depends on
  `loading.confirm`). They replace the hard-coded Admin check for the responsible-user picker on New CMR and the
  "Loaded by" picker in the Outbound single and batch dialogs; the "Loaded by" picker is now also on the mobile scan
  confirmation. Without the permission the server records the signed-in user (`resolve_shipment_responsible()`).
- Migration 028 seeds both as denied for every non-admin role (Operator, Viewer and custom roles); Admin always has
  them. Both are write permissions under a read-only licence.

### Fixed
- Outbound: the scanned count ("0/10 scanned") in the batch-select column now always sits on the same line as the
  checkbox, on desktop and in the mobile card view, instead of under it. The hint is one step smaller (13px instead
  of 14px) and never wraps; on desktop the select column has a fixed 164px width, wide enough for the longest hint in
  EN/PT/NL ("10/10 escaneados").
- Outbound, desktop widths 900–1199px: the eight columns no longer fit side by side (SH ran into Customer and the
  headers overlapped). In that range each shipment is now a compact card with its cells in a four-column grid, each
  labelled; the full table is used from 1200px, and the single-column cards below 900px are unchanged.

## 2.2.1

Patch release (PATCH), CSS only, no migration. Package: `2.2.0 → 2.2.1`.

### Fixed
- Outbound: in the batch-select column the scanned count ("0/10 scanned") wrapped under the checkbox on some rows
  and stayed beside it on others, so rows did not line up. The count now always sits under the checkbox
  (`.loading-batch-select` is a column), and the 8-column widths give the select column 10% and the carrier column
  23% (CRN 13%).

## 2.2.0

Feature release (MINOR) with one additive migration, `027_shipment_planned_transport.sql`. Package:
`2.1.3 → 2.2.0` (production on 2.1.1 goes to 2.1.3 first). No new permission. The printed CMR is unchanged.

### New CMR
- Optional **planned transport details** next to the planned carrier: Planned pickup date, Driver name, Truck plate,
  Trailer plate (`shipments.planned_pickup_date` / `planned_driver_name` / `planned_truck_plate` /
  `planned_trailer_plate`, all NULL-able). None is required; only the format is checked (valid date, driver name up
  to 100 characters, plates up to 40, plates stored upper-case). Planning data only: not printed on the CMR and
  never written to the actual loading fields (`loaded_carrier`, `truck_plate`). Recorded in the "CMR created" and
  "Correction" history. The inputs are shown only once migration 027 has run (`shipment_planned_transport_ready()`).
- The **CMR date is set by the server**: the installation's local date when the CMR is created, and the date of the
  correction when a valid correction is saved (`shipment_cmr_date_today()`); any posted `cmr_date` is ignored. The
  form shows it read-only. A reprint without changes keeps the stored date. Boxes 4 and 21 of the printed CMR keep
  printing `cmr_date`; the print layer (`app/core/documents.php`, CMR field positions) is untouched. Corrections now
  record `cmr_date` in the history, so a changed date shows as "CMR date: old → new".

### Shipment details, Outbound, search
- Shipment details list the planned details when they are filled in.
- Outbound: new **Planned pickup** column; the planned driver and truck / trailer plates appear under the carrier.
  The page and its auto-refresh (`loading-data`) now share one query, `loading_pending_rows()`
  (`app/core/planned_transport.php`). The scan page's confirmation form and the batch confirmation pre-fill the
  truck plate from the planned truck plate (batch: only when every selected shipment has the same one).
- Shipment search and global search also match the actual truck plate and the planned driver / truck / trailer
  plates (`shipment_search_transport_columns()`).

### Other
- `install_demo_data()` gives two demo shipments planned details.
- Tests: `tests/v220_planned_transport_test.php` (save/validate/correct/history against the SQLite shim with the 027
  columns, plus static wiring). Re-pinned: DM-1/DM-2 stylesheet hashes (three colourless rules and the 7/8-column
  Outbound widths, mirrored in `tests/fixtures/theme_gallery_reference.css`), migration count 28, What's new order.

## 2.1.3

Three-fix release (PATCH), found while preparing the product video against a fresh 2.1.2 installation. No new
migration, no new permission. Packages are built for both `2.1.1 → 2.1.3` (production) and `2.1.2 → 2.1.3`.

### Loading / scanning
- Fixed pallet scans being rejected ("not a pallet label") when the shipment number contains a hyphen.
  Sequential shipment numbers (`sh_sequence_next()` with marker `-`, e.g. `NL2611-0001`, the default numbering of
  a new installation until its reference format is learned) and typed manual SH (`[A-Z0-9-]`) give pallet codes
  such as `NL2611-0001-P01`, which `pallet_scan_parse()` (`app/core/scanning.php`) did not accept. The pattern now
  allows hyphens after the first character; the code must still exist as a pallet, camera scans still need a valid
  HMAC token, and the wrong-shipment check is unchanged. Reference-based numbers (`NL2610370010`) are unaffected.
  Test: `tests/v220_scan_hyphen_sh_test.php`.

### Installer
- Fixed `bin/fncontrol-install.php --demo` stopping with `SQLSTATE[22007]`: `install_demo_data()`
  (`app/core/install.php`) now passes `cmr_date` (today, Europe/Amsterdam). Test:
  `tests/v220_install_demo_cmr_date_test.php`.

### Product name
- The interface now shows the product name **fnCtrl** instead of the legacy "fnControl": footer and tab titles
  (`app/core/render.php`, `public/login.php`, `public/privacy.php`), `product_name()`, PWA manifest name, the
  unavailable/not-configured pages, the TOTP label and issuer for new enrolments, What's new texts and 25 strings
  in each of `lang/en.php`, `pt.php`, `nl.php`; "FNCTRL Analytics" became "fnCtrl Analytics". Internal identifiers
  are unchanged on purpose: the update-manifest `app` id `fnControl`, signed licence/update message prefixes,
  User-Agent strings, cookie/storage keys, log tags and file names. Test: `tests/v220_brand_name_test.php`.

## 2.1.2

Two-fix release, both found in a post-release UI/UX audit of the live 2.1.1 installation. No new migration, no
new permissions, no database or logic change — CSS and copy only.

### Carriers
- Fixed the carrier street/postcode/country address running into the carrier's name on one line in the Carriers
  list (`app/views/carriers.php` has printed them without a separator since before 2.0.0; `.carrier-address` had
  no CSS rule anywhere in `public/assets/app.css`, so the browser's default inline display applied). Added
  `.carrier-address{display:block}`. No markup change, no data change.

### Analytics
- Fixed the "By status" footnote on the Reports page, which concatenated six separate lang keys with hardcoded
  symbols and produced a grammatically broken sentence in English, Portuguese and Dutch. Replaced it with one new
  lang key per language (`report_status_formula`), a complete sentence with placeholders filled in via `t()`.
  `report_status_breakdown` and `report_share` are unchanged and still used elsewhere on the page. No change to
  the underlying counts or calculations.

## 2.1.1

Single-fix release. One migration-free change, no new permissions, no UI change.

### Security
- Fixed SEC-01: `attempt_login()` (`app/core/auth.php`) cleared the `login_attempts` failure counter immediately
  after password verification succeeded, even while two-factor authentication was still pending. Wrong TOTP codes
  are recorded in the same table (via `public/login.php`'s `verify_2fa` action), so an attacker who already knew
  the password could repeatedly "reset" the counter by re-submitting it, defeating the 5-failures/15-minute
  lockout meant to limit brute-forcing the second factor. Introduced `login_failures_clear(string $ip, string
  $login): void` in `app/core/auth.php`, called only after a COMPLETE sign-in (password and, when 2FA is enabled,
  a valid code) — from `attempt_login()`'s trusted-device and no-2FA branches, and from `totp_verify_pending_login()`
  in `app/core/totp.php` on success. Added a regression test (`tests/totp_login_flow_test.php`) that fails without
  the fix. PATCH per SemVer; the "What's new" entry is admin-only and deliberately generic.

## 2.1.0

Audience-aware "What's new" plus a handful of UI/UX re-audit fixes. No new permissions, no database migrations.

### What's new
- `app/data/changelog.php` entries can now carry `'audience'=>'admin'` (default `'user'`); `app/views/changelog.php`
  filters items (and whole version cards, when every item in a version is admin-only) by whether the signed-in
  user has the admin role. Admin → What's new now shows every change, including administrative ones, instead of
  only the ones end users see.

### Outbound / History / Appearance
- Fixed the mobile bottom-tab label for the Outbound route, which could still read "Loading".
- History's filter bar now adapts to mobile screens the same way Customers and Carriers already did.
- The Light/Dark/Automatic switch in the header is now easier to see against the dark mobile header.
- Small accessibility improvements to keyboard focus and screen-reader support across menus and search.

## 2.0.0

UI/UX redesign built on `feature/v2.0.0-ui-redesign`, reviewed by Felipe before merge. No new permissions,
no database migrations — every admin sub-page keeps its original `can()` check; this release only
restructures navigation, layout and a handful of list/detail views.

### Navigation
- `$main` nav reordered: Dashboard → Analytics (moved out of ADMIN, same `reports.view` permission) → New
  CMR → Shipments → Outbound → Customers → Carriers.
- `loading` route relabelled "Outbound" (new `nav_outbound` lang key); the route itself, its permission
  (`loading.view`) and the unrelated, pre-existing `loading` key (used for "Loading…" spinner text
  elsewhere) are untouched.
- The ADMIN sidebar collapses from 9 links to 4 (General Settings, Users, Page Setup, History). General
  Settings, License, Updates, Database and Integrity are now one `admin_fnctrl_tabs()` tab group + breadcrumb
  (`app/core/render.php`), shared by `settings.php`/`license.php`/`system-update.php`/`update-database.php`/
  `integrity.php`; each view keeps its own `require_perm()` call unchanged.
- The Appearance (Light/Dark/Automatic) toggle moved from `settings.php` (gated by `admin.settings`) into
  the topbar, available to every logged-in user; no new JS, reuses `initThemeSwitch()`.
- Topbar: the old 3-link language switcher and the separate "Name ▾" profile dropdown (password/logout)
  are replaced by a single language dropdown; password/logout now live in the sidebar footer only.

### Dashboard
- Removed the Fase 3 (v1.9.0) `$showAnalytics`/`$dashF`/`$dashCompare` comparison panel, confirmed via git
  history to be the only thing that phase added — the Top 5 customers/carriers rankings and Recent
  shipments list predate it and are unchanged.

### Customers / Carriers
- Row actions decluttered: only "Edit" stays visible; Verify (Customers) and Activate/Deactivate move into
  a new "⋯" row menu (`.row-menu`/`.row-menu-dropdown`).
- Status columns use the existing `.status-pill` component (already used on Users) instead of plain text.
- The separate CSV import panel and "Export CSV" link are combined into one "Import/Export ▾" menu
  (`.import-export-menu`), shown whenever the user can import, export, or both.

### History
- Each timeline entry is classified session/system/operational (`history_event_category()`) with a left
  border colour and icon.
- New "Hide session events (login/logout)" filter, on by default; never applied to the per-shipment
  partial dialog.

### Search
- "/" now focuses global search (alongside the existing Ctrl+K/Cmd+K), unless focus is already in a text
  field.
- A small localStorage-backed "recent searches" list (last 5) shows as a dropdown on focus when the field
  is empty.

### What's new
- Considered and decided against removing the "What's new" link for this release — a major redesign is
  exactly when users most need it. `app/data/changelog.php` gets a new 2.0.0 entry (user-facing items only).

### CSS
- All new rules reuse existing design tokens only (no new colour literals); the DM-1/DM-2 pinned-hash dark
  theme tests (`tests/v170_dm1_theme_tokens_test.php`, `tests/v170_dm2_dark_theme_test.php`) were re-pinned
  four times over the course of this release following the project's established procedure (mirror into
  `tests/fixtures/theme_gallery_reference.css`, recompute both SHA-256 constants, dated comment).

## 1.9.0

Validated in development/staging (lint 236/236, tests 148/148) — see `docs/RELEASE_PROCESS.md` for the
remaining steps (staging install against a MariaDB 11.8 copy of production, including rollback, before
production). No migration from this release has been run against production yet.

### FNCTRL Analytics (new module)
- New reports module (`app/views/reports.php` + `app/core/reports.php`, the shared aggregation layer also
  used by the Dashboard, below): shipment and pallet volume (`shipments.pallets`, never a raw pallet-scan
  row count), grouping by customer and by carrier (loaded vs. planned, kept as two genuinely distinct
  options — loaded only counts a shipment once it has actually loaded by that carrier), an operational
  status breakdown (Printed is the rollup of Pending+Partial+Loaded, not a sibling status), period-over-
  period comparison, CSV export (aggregated figures only, same CSV-formula-injection guard as
  Shipments/Customers/Carriers), and saved filters private to the user who created them.
- Licensed as its own, independent module (`analytics`), enforced in the backend
  (`license_perm_allowed()`) ahead of any role or per-user permission check — no permission can grant
  access without the licence. New permissions `reports.view`/`reports.export`, denied by default for
  Operator and Viewer (Admin only); export requires view.
- New migrations: `024_saved_filters.sql`, `025_shipments_analytics_indexes.sql` (indexes on
  `shipments.loaded_at` and `shipments.loaded_carrier`; `customer_id` was deliberately **not** re-indexed —
  it is already indexed as the referencing column of the existing `fk_ship_customer` foreign key),
  `026_reports_permissions.sql`. None of the three has been run outside development/staging.

### Dashboard
- Added an optional period-comparison panel, visible only to users with `reports.view` (i.e. only when
  Analytics is licensed and permitted for that role), built entirely on the same `report_filters_normalize()`
  /`report_compare()` functions the Analytics module uses — no separate aggregation logic. Existing KPIs,
  their links to Shipments, the 14-day activity chart, the fixed top-customers/top-carriers rankings and the
  recent-shipments list are all unchanged; a user without the licence sees exactly what they saw before.

### History
- History no longer silently cuts off at 1000 rows: the list is paginated (50 per page) once a filtered
  result exceeds one page, with a page/total indicator and all existing filters and ordering preserved.
  The admin partial export (used elsewhere) keeps its original unpaginated behaviour.

### Shipments
- The reprint list now shows a notice when it is using its default search window (reading the real
  `reprint_search_days` setting rather than a hardcoded number), so it is clear results are scoped rather
  than complete. The notice disappears once an explicit period or date range is chosen.

## 1.8.0

### Appearance
- Added a dark mode: a Light / Dark / Automatic (follow device) control under Settings → Appearance. The CSS theme
  itself (125 colour tokens, `:root[data-theme="dark"]`) already existed, tested, since 1.7.0 but had no way to be
  turned on; this wires it up with a small CSS-policy-compliant external script (`assets/theme-init.js`) that sets
  the theme before first paint to avoid a flash of the wrong theme. The choice is saved per-browser (localStorage),
  not per-account — no database change; see `docs/SPEC.md` §12 for the fuller per-user/5-palette plan this is a
  first step toward.
- Applied to every page that renders its own `<head>`: the main app shell, the login page, and the privacy page.

### Documentation
- Corrected the version header in `release/production/SECURITY.md` (was still 1.7.1) and rewrote `README.md` to
  remove references to deleted files and describe the workflow actually in use.

### Shipments
- Fixed a double-submission gap on the main "new shipment" form: a double-click, a browser "resend form" after a
  dropped connection, or a repeated request made with no JavaScript could create two shipments from what the user
  experienced as a single submission. The form now carries a one-time, session-bound token; the server claims and
  records it in the **same database transaction** as the shipment write itself (new `shipment_create_attempts`
  table, migration `023_shipment_create_attempts.sql`), so a resubmission of the same attempt replays the original
  result rather than writing a second shipment. No change to SH numbering, reference modes, or any existing
  validation rule. Not a security fix.

## 1.7.3

### Loading
- Fixed a layout-spacing bug in the Camada 1 batch-select checkbox: the checkbox and its "x/y scanned" hint had no
  gap between them and could visually crowd or overlap on narrow/mobile widths.

### Admin / What's new
- The in-app "What's new" page (`app/data/changelog.php`) had not been updated since 1.3.0 even though VERSION
  reached 1.7.2. Added entries for 1.7.1 and 1.7.2.

## 1.7.2

### References
- The customer-reference format wizard now accepts a reference whose counter embeds a single letter (e.g.
  `3D0035`), not only a plain digit counter — previously three otherwise-consistent examples were rejected as
  inconsistent if only one of them had this shape.

### Loading
- Fixed a layout shift in the Camada 1 batch-action bar: selecting the first shipment row no longer moves the rows
  below it.
- Corrected the loading-scan manual-entry placeholder example.

## 1.7.0

First consolidated release. It replaces the per-patch history (1.0.x to 1.6.1). The full history stays in git; no
earlier version notes are shipped.

### Updates
- Update packages are format 2. Each package declares, in `base`, the SHA-256 that every file it replaces or deletes
  must have in the installation. The server refuses the package, before any change, when an installed file differs or
  when a new file already exists locally. The `VERSION` file is no longer the only check.
- The release builder `bin/fncontrol-build-update.php` creates the package from two clean trees (the base release and
  the new release). It declares the base hashes itself, lists new migrations and never includes `storage/`, `config.php`
  or `.git/`.
- An update is checked before the update lock is taken and before any file is touched.

### Database
- Migrations run under a named lock (`fncontrol_migrations`), so two runs cannot overlap.
- Migration SQL is split by one shared splitter; statements that the runner cannot apply safely are rejected.

### Security and operation
- Security headers are sent on every response: `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- PHP errors are not shown to visitors; they go to the log.
- The installer checks the `zip` and `fileinfo` PHP extensions.

### Upgrade
- Upgrade only from the exact release tree the package declares. A package built for another base is refused. See
  `release/production/UPGRADE.md`.

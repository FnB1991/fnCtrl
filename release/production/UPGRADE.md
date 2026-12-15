# fnCtrl — upgrade an existing installation to 2.14.0

**2.14.0** is a MINOR release on top of 2.13.0 (hosted mode for installations a hosting operator runs). **No
migration, no new permission, no REST API change.** Package `fnctrl-update-2.13.0-to-2.14.0`; it requires exactly
**2.13.0**. Maintenance mode as for every release.

What changes for an existing installation: nothing, unless its `config.php` gets the new optional sections
(`hosted`, `mail`, `verification`; see `config.sample.php` and CHANGELOG). A new command-line tool,
`bin/fncontrol-update.php`, can apply later update packages without the web page.

## 2.13.0

**2.13.0** is a MINOR release on top of 2.12.1 (installation registration with fnAdmin). **No migration, no new
permission, no REST API change.** Package `fnctrl-update-2.12.1-to-2.13.0`; it requires exactly **2.12.1**
(an installation on 2.12.0 installs `fnctrl-update-2.12.0-to-2.12.1` first).
Maintenance mode as for every release.

Before installing it, on the supplier side:
- fnAdmin **1.6.0** must be live (it answers `/api/register.php`).
- The Cloudflare tunnel rule of `licence.fnsolutions.online` must include the new path:
  `^/api/(check|update-download|register)\.php$`.

What changes for an existing installation:
- A **licensed** installation behaves exactly as before (the normal online check). Nothing is sent that was not sent
  before.
- An installation **without** a licence now registers itself with fnAdmin every minute (licence-check cron). The
  supplier can deliver its licence automatically or block it. Its Licence page shows a "Registration with the supplier"
  card with the state and the list of data that is sent.
- New installations need the first administrator's e-mail address (installer and installer panel 1.1.1).

## 2.12.0

**2.12.0** is a MINOR release on top of 2.11.3 (new loading workflow on Outbound and the scan page). **No migration, no
new permission, no new setting, no REST API change.** Package `fnctrl-update-2.11.3-to-2.12.0`; it requires exactly
**2.11.3** (install 2.11.3 first: it carries migration 032, which combined loadings need). Maintenance mode as for
every release.

What changes for an existing installation:
- Outbound shows a Loading column (state and action per shipment), an instruction line, select-all and a contextual
  bar for loading several shipments together. The scan page shows two steps, per-shipment progress and a locked
  combined confirmation until every pallet is scanned. "Cancel loading" is now "Stop and reset scans".
- Tell operators about the new labels: "Start loading" (was "Start"), "Stop and reset scans" (was "Cancel loading").
- Browsers load the new `app.css`, `app.js` and `loading-scan.js` (cache-busted asset URLs); an open scan page keeps
  working until it is reloaded, and scans waiting on a device are sent after the update.

## 2.11.3

**2.11.3** is a PATCH (hotfix) release on top of 2.11.2. **One migration (`032_scan_events_group_scope.sql`), no new
permission, no new setting, no API change.** Package `fnctrl-update-2.11.2-to-2.11.3`; it requires exactly **2.11.2**
(an installation on 2.11.1 needs a package built from 2.11.1, which carries the 2.11.2 changes too). Maintenance mode as
for every release; take the usual backup first (the update writes its own "before migrations" backup as well).

What changes for an existing installation:
- The update runs migration 032 itself: `scan_events.sh_expected` becomes `VARCHAR(1024)`. Existing scan records are
  kept unchanged; the statement takes a moment on a large `scan_events` table. General Settings › Database then shows
  33 migrations applied and nothing to run.
- Combined loading sessions of three or more shipments can scan again. A combined loading is limited to 30 shipments.
- Scan error messages distinguish a lost connection, a refused request and a server error.

## 2.11.2

**2.11.2** is a PATCH release on top of 2.11.1. **No migration, no new permission, no new setting.** Package
`fnctrl-update-2.11.1-to-2.11.2`; it requires exactly **2.11.1**. Maintenance mode as for every release. Nothing to
prepare before installing.

What changes for an existing installation:
- The integration API now follows the licence state: when the licence is blocked (revoked, customer suspended, or not
  confirmed online for more than 7 days) every API request answers `403 licence_blocked`; when it is read-only (ended)
  reads still work and writes answer `403 licence_read_only`. Calling systems should treat both as "stop and alert".
- `422 validation_failed` answers now fill `errors[].field` for the checks shared with the New CMR form.
- System health has three more lines: licence, webhook deliveries (only when a webhook address is set) and integrity
  baseline. An installation that was never updated through System update shows "Integrity baseline present: No"
  until this update writes it.

## 2.11.1

**2.11.1** is a PATCH release on top of 2.11.0: screen layout fixes (UI-01 to UI-29), New CMR field errors and a new
service worker cache name for the installed phone app. **No migration, no new permission, no new setting, no API
change.** Package `fnctrl-update-2.11.0-to-2.11.1`; it requires exactly **2.11.0**. Maintenance mode as for every
release. Nothing to prepare before installing. After installing, browsers load the new CSS and JavaScript through the
`?v=` version parameter; an installed phone app refreshes its offline page the next time it opens online.

## 2.11.0

**2.11.0** is a MINOR release on top of 2.10.1: API order isolation per token, webhook SSRF protection and atomic
delivery claim, SMTP sign-in only over encryption, password-reset and proof-of-delivery rate limits, loading-photo
retention, trusted-proxy ranges and licence offline e-mails. **No migration, no new permission.** Package
`fnctrl-update-2.10.1-to-2.11.0`; it requires exactly **2.10.1**. Maintenance mode as for every release.

Before installing:
- **Loading photos older than 365 days are deleted** by the first housekeeping run after the update (owner decision
  O3). Copy any you must keep off the server first (`storage/shipment-files/<year>/<month>/`, kind `loading`).
- **SMTP with a user name and encryption "none"** stops sending after the update (System health shows it red). Switch
  General Settings › Email to STARTTLS or SSL/TLS, or clear the user name for a relay without sign-in.
- **Webhook receiver** must be a public HTTPS server. An address that resolves to a private, local or reserved network
  stops receiving deliveries (they are retried and then fail, as History shows).
- **API behind a reverse proxy** that does not pass HTTPS itself (`HTTPS`/`REQUEST_SCHEME`): `X-Forwarded-Proto` now
  counts only when the proxy is in "Trusted proxy IP addresses". Check System › Integrity: "Trusted proxy" must say yes.

After installing:
- API tokens: existing tokens keep reading and cancelling every API order (shown as "all API orders (token created
  before 2.11.0)" in General Settings › API). A new token sees and cancels only its own orders; tick
  `shipments:read-all` only for a system that must read every token's orders. To isolate an old integration, create a
  new token and revoke the old one. `docs/API.md` describes it.
- Webhook delivery is at least once: receivers de-duplicate by `id` / `X-fnCtrl-Delivery` (unchanged advice).
- Trusted proxies accept CIDR ranges (at least /8 for IPv4, /16 for IPv6); an invalid entry refuses the save.
- Licence: with e-mail set up, administrators with an e-mail address get one e-mail after 3 and after 6 days without
  contact with the licence server (`INSTALL.md` §9).
- "Forgot password?" counts every request (10 per IP address per hour); the POD page accepts 20 posts per IP address
  per hour. Both counters live in `login_attempts` and do not affect sign-in throttling.

## 2.10.1

**2.10.1** is a PATCH release on top of 2.10.0: cron tools during maintenance, backup monitoring, free-space check
and 14-day retention of the shipment files archives, faster restore with `--cleanup`, no database write on GET, and
document fixes. **No migration, no new permission, no API change.** Package `fnctrl-update-2.10.0-to-2.10.1`; it
requires exactly **2.10.0**. Maintenance mode as for every release.

After installing:
- Cron monitoring: the scheduled jobs now exit **3** when `config.php` is missing and **4** when they skipped their
  work because maintenance mode is on (reason on stderr). See the table in `INSTALL.md` §7. During maintenance the
  backup and the licence check keep running; housekeeping waits for its next run.
- System health has three backup lines: "Daily backup job" (warns at 26 hours once the scheduled backup has run),
  "Latest shipment files archive", and "2FA key included in backups" (shown whenever users have 2FA).
- Shipment files archives older than 14 days are removed with the next backup (the newest archive is always kept);
  database dumps keep the retention set in General Settings. Copy any older files archive you want to keep off the
  server before the first 2.10.1 backup.
- A language chosen in the header is saved to the user's profile by the page (a POST); with JavaScript off it lasts
  for the session.
- Restore: `bin/fncontrol-restore.php --cleanup` and moving files back from `.orphaned/` (`ROLLBACK.md` §4).

## 2.10.0

**2.10.0** is a MINOR release on top of 2.9.3: data integrity and recovery (backup format 2 with manifest and files
archive, command-line restore tool, loading photos and proof of delivery saved in the same transaction as the record,
orphan file quarantine). **No migration, no new permission.** Package `fnctrl-update-2.9.3-to-2.10.0`; it requires
exactly **2.9.3**. Maintenance mode as for every release.

After installing:
- Take a backup (System update › database page, or `php bin/fncontrol-backup.php`). Next to the dump you now find
  `<name>.manifest.json`; the daily (scheduled) backup also writes `<name>.files.tar.gz` (or `.files.tar.gz.fncb` when
  a backup public key is set) with photos, signatures, documents and the label logo. Turn this off in General Settings
  › System › "Include shipment files in scheduled backups" if the backup folder grows too large.
- The 2FA key (`storage/secrets/totp.key`) goes into the files archive **only when backups are encrypted**. Without a
  backup public key and with users who use 2FA, System health warns that the 2FA key is not backed up; keep your own
  offline copy.
- Copy the whole set (dump, manifest, files archive) off the server. Check a copy with
  `php bin/fncontrol-restore.php <dump.sql.gz> --verify-only` (decrypt `.fncb` files first, on the computer that holds
  the private key).
- The backup cron (`bin/fncontrol-backup.php`) now exits with **2** when the dump is fine but the files archive failed;
  check the cron mail or log.
- Daily housekeeping moves files that no record points to into `storage/shipment-files/.orphaned/<date>/` and deletes
  them after 30 days. To only list them: `php bin/fncontrol-housekeeping.php --check-files`.
- System health has five new checks (latest backup complete, backup folder size, history triggers, shipment files
  missing, 2FA key not backed up). Right after the update "Latest backup complete" warns until the first 2.10.0 backup
  exists.
- Restore: see `ROLLBACK.md` §4 (command line only).

## 2.9.3

**2.9.3** is a PATCH release on top of 2.9.2: PHPStan level 10 (maximum) typing across the code, no behaviour change.
**No migration, no new permission.** Package `fnctrl-update-2.9.2-to-2.9.3`; it requires exactly **2.9.2**.
Maintenance mode as for every release.

## 2.9.2

**2.9.2** is a PATCH release on top of 2.9.1: batch loading of two or more shipments no longer fails, Revert loading is
refused once a delivery is recorded and clears the seal number, QR code deprecation notice removed, login pattern in
the user dialog fixed. **No migration, no new permission.** Package `fnctrl-update-2.9.1-to-2.9.2`; it requires
exactly **2.9.1**. Maintenance mode as for every release.

## 2.9.1

**2.9.1** is a PATCH release on top of 2.9.0: layout fixes (General Settings switches, required mark in dialogs).
CSS and one view only. **No migration, no new permission.** Package `fnctrl-update-2.9.0-to-2.9.1`; it requires
exactly **2.9.0**. Maintenance mode as for every release.

## 2.9.0

**2.9.0** is a MINOR release on top of 2.8.3: CMR on plain A4 with copy marks, one-copy reprint, several CMRs in one
PDF, duplicate and shipment templates, seal number and loading photos, proof of delivery (QR code, receiver page, POD
PDF), install as a phone app, Excel-friendly CSV exports. **One migration (`031_print_templates_pod.sql`), two new
permissions (`shipments.templates`, `shipments.pod`, both granted to Operator, denied to Viewer).** Package
`fnctrl-update-2.8.3-to-2.9.0`; it requires exactly **2.8.3** (install 2.8.3 first; never 2.8.2).

Before installing:
- Maintenance mode and a fresh CloudPanel backup, as for every release with a migration (additive only).
- **If the API is switched on:** from 2.9.0 it also needs the licence module `api`. Without it the API answers as
  switched off right after the update. Order: install 2.9.0, then issue the renewed licence with `api` (and `pod` if
  wanted) in fnAdmin 1.5.5 and install it on the Licence page. Do **not** issue a licence with `pod` or `api` before
  2.9.0 is installed: 2.8.x refuses a licence with a module it does not know.

After installing:
- The update runs migration 031 itself; General Settings › Database then shows 32 migrations applied and nothing to
  run (checked on a 2.8.3 test installation).
- Existing installations keep **pre-printed** CMR forms; Page setup › CMR paper switches to plain A4. "Print the seal
  number" is off.
- Proof of delivery, loading photos and install as a phone app are off (General Settings). Proof of delivery also needs
  the licence module `pod`; the QR code is printed only while it is active. The receiver page is `https://<site>/pod.php`
  (public, no sign-in); `pod.php` must be reachable like `index.php`.
- Uploaded photos and documents go to `storage/shipment-files/` (outside `public/`); include it in the backup.
- The daily housekeeping run deletes proof of delivery records, signatures and photos older than 2 years.

## 2.8.3

**2.8.3** fixes 2.8.2, in which every page except the sign-in page answered HTTP 500. **Do not install 2.8.2.**

- From **2.8.1**: package `fnctrl-update-2.8.1-to-2.8.3` (requires exactly 2.8.1). Maintenance mode as for every
  release. No migration, no new permission.
- If **2.8.2** is already installed, the System update page cannot open (it is one of the broken pages). Replace
  `public/index.php` with the 2.8.3 file by hand (as the site user, then reload PHP-FPM so OPcache picks it up); the
  installation then works and reports 2.8.2. Then install `fnctrl-update-2.8.2-to-2.8.3` from System update to bring
  every file and `VERSION` to 2.8.3.

## 2.8.2

**2.8.2** is a PATCH release on top of 2.8.1: internal code typing for PHPStan level 9, no behaviour change. **No
migration, no new permission.** Package `fnctrl-update-2.8.1-to-2.8.2`; it requires exactly **2.8.1**. Maintenance
mode as for every release.

## 2.8.1

**2.8.1** is a PATCH release on top of 2.8.0: e-mail line endings are written as CRLF (2.8.0 wrote CR CR LF, which
spam filters can score as malformed). PHP files only. **No migration, no new permission.** Package
`fnctrl-update-2.8.0-to-2.8.1`; it requires exactly **2.8.0**. Maintenance mode as for every release.

## 2.8.0

**2.8.0** is a MINOR release on top of 2.7.2: outgoing e-mail through the company's own SMTP server (password reset
link, invitation of new users, Email CMR as a PDF with the full form) and an integration API with tokens, an Incoming
orders queue and a signed webhook (`docs/API.md`). **One migration (`030_email_and_api.sql`) and one new permission
(`shipments.email`, "Email CMR", denied for every role except Admin).** Package `fnctrl-update-2.7.2-to-2.8.0`; it
requires exactly **2.7.2**.

Before installing:
- Maintenance mode as for every release. Take the CloudPanel backup first: the migration adds two columns and five
  tables (all additive; nothing is changed or removed).
- After the files, run the database update (General Settings › Database), as for 2.2.0 and 2.3.0.

After installing:
- Nothing changes for users until an administrator switches something on. E-mail: General Settings › **Email** (server,
  sender, then tick the features and send a test message). API: General Settings › **API**.
- Users need an e-mail address (Users › edit) for the "Forgot password?" link. Customers can get one for Email CMR.
- Give "Email CMR" to other roles in Users › Roles if they should send CMRs.
- Webhook retries: add a second cron line when the webhook is used,
  `0-59/5 * * * * php <site>/bin/fncontrol-housekeeping.php --webhooks`. The daily housekeeping run also cleans the new
  tables.
- The API answers at `https://<site>/api/v1/…`. The example nginx configuration already sends unknown paths to
  `index.php`; on a server that does not, use `https://<site>/api.php?path=/v1/…`.
- The API is not yet tied to a licence module; it is off by default on every installation.

## 2.7.2

**2.7.2** is a PATCH release on top of 2.7.1: countries are printed as the full English name from one country table
("NL" → "The Netherlands"), CMR box 4 shows the sender country, and the SH number is printed in full unless its prefix
is pre-printed on the form. PHP, JavaScript, language and data files. **No migration, no new permission.** Package
`fnctrl-update-2.7.1-to-2.7.2`; it requires exactly **2.7.1**.

- After the update, check Settings › Company › Sender country: it is box 4 of the CMR now.
- Page setup › SH prefix pre-printed on the form shows "NL" (the old behaviour). Change it only if your forms carry
  other letters, or none.
- Optional: `php bin/fncontrol-country-check.php` lists stored countries that are abbreviations or another spelling;
  `--apply` corrects customers, carriers and the sender country.
- Maintenance mode as for every release.

## 2.7.1

**2.7.1** is a PATCH release on top of 2.7.0: the Licence page shows **Updates: Included / Not included**, and System
update explains why no update is offered. PHP and language files only. **No migration, no new permission.** Package
`fnctrl-update-2.7.0-to-2.7.1`; it requires exactly **2.7.0**.

- The Updates row appears after the first licence check that comes from fnAdmin 1.5.4 or later (update fnAdmin
  first). With an older fnAdmin the row stays hidden and System update keeps the 2.7.0 text.
- Maintenance mode as for every release.

## 2.7.0

**2.7.0** is a MINOR release on top of 2.6.0: updates offered by the supplier's licence server appear on System
update and can be downloaded and checked there. PHP and language files plus one new file
(`app/core/update_online.php`). **No migration, no new permission.** Package `fnctrl-update-2.6.0-to-2.7.0`; it
requires exactly **2.6.0**.

Before installing:
- Maintenance mode is required (the built-in updater turns it on), as for every release; see 2.6.0 below for the
  OPcache note after a manual copy.
- Nothing to configure. The first licence check after the update (cron, every minute) stores the offer, if fnAdmin
  has one for 2.7.0. The download goes to `licence.fnsolutions.online` over HTTPS, the same host as the licence check,
  so a firewall that allows the check allows the download.
- An offered package is never applied by itself: an administrator presses **Download and check**, reviews the plan
  and confirms with the password, exactly as for an uploaded package. Uploading by hand keeps working.

After installing: System update shows "No update is offered for this version" until the supplier signs a newer
package for 2.7.0.

## 2.6.0
**2.6.0** is a MINOR release on top of 2.5.0: engineering remediation from the 2026-12-07 audit (central CSRF check,
database-scoped named locks, route table, fewer queries per request, History date filter in local days, carriers
CSV import that skips bad rows) and one new optional Page setup field, "Default goods description". PHP, JavaScript,
CSS and language files; three unused font files are removed. **No migration, no new permission.** Package
`fnctrl-update-2.5.0-to-2.6.0`; it requires exactly **2.5.0**.

Before installing:
- **Maintenance mode is required** (System update page; the built-in updater turns it on). Do not install with users
  working: files are replaced one by one, and a request that starts while the copy is half done can load a mix of old
  and new files (for example, a 2.6.0 file that declares a function a 2.5.0 file already declared ends that request
  with a fatal error). Data is not damaged by this, but such requests fail. Wait until open requests have finished
  (a few seconds) after turning maintenance mode on.
- Lock names: while the newest change time of `VERSION` and `app/core/*.php` is under 24 hours old, 2.6.0 also takes
  the old, unscoped lock names (`cmr_shipment_write`, `fncontrol_migrations`, `fncontrol_user_slot`), so a long
  request still running 2.5.0 code and a 2.6.0 request do not write shipments at the same time. After that only
  `<database>.<name>` is used, and two installations on one MariaDB server stop waiting on each other. Nothing to
  configure. With OPcache `validate_timestamps=0`, reload PHP-FPM after the update (as for every release), otherwise
  workers keep running the old code past the window.
- OPcache: the built-in updater resets OPcache in the PHP-FPM pool that runs it. After a **manual** file copy
  (method B), or if the site runs in more than one PHP-FPM pool, reload PHP-FPM before leaving maintenance mode: with
  the default `opcache.revalidate_freq=2`, requests in the first seconds can otherwise combine cached old files with
  new ones (seen in the local upgrade test, where the PHP server runs in a separate process from the updater).
- A POST from a browser whose session has expired now returns to the sign-in page (not an error page).
- Every POST is now also checked centrally for the CSRF token. The token itself does not change, so forms already
  open in a browser keep working.
- The goods text used when a New CMR leaves it empty stays "Computer Parts" until an administrator sets another one
  in Page setup.

Verify: the footer shows v2.6.0; create one New CMR and print it; on History filter today's date: today's entries,
including those after midnight local time, are listed.

Roll back: System update → "rollback latest files" (see `ROLLBACK.md`, section "2.6.0"). No database step is needed.

---

## 2.5.0

**2.5.0** is a MINOR release on top of 2.4.1: the New CMR compares the typed customer with the saved customers field
by field, standardizes letter case ("acme gmbh" → "Acme GmbH"), and runs the online address check in the background
instead of on save; Customers gets "Standardize saved customers". PHP, JavaScript, CSS and language files; no
migration, no new permission. Package `fnctrl-update-2.4.1-to-2.5.0`; it requires exactly **2.4.1** (apply 2.4.1
first). `storage/` must stay writable, as before: online check results are kept in `storage/verification/cache/`.

Behaviour changes to know before installing:
- **No review screen on save.** Suggestions from the online check appear beside the customer fields while the form
  is filled in; a suggestion that is not taken is saved as typed.
- **Saved customers win.** A New CMR for a customer that is already saved prints the saved, standardized details.
- After installing, an administrator can open Customers → "Standardize saved customers" to preview and apply the
  same standardization to the existing records.

Verify: on New CMR type a saved customer in lower case and leave the field: "Saved customer found" appears and the
fields show the saved spelling.

---

## 2.4.1

**2.4.1** is a PATCH release: the Customers/Carriers "⋯" row menu is no longer cut off (also on phone cards),
Activate/Deactivate can no longer be flipped back by a double click, and short tables (System health, shipment
details) no longer scroll sideways on laptops and tablets. PHP, JavaScript, CSS and language files; no migration, no
new permission. Package `fnctrl-update-2.4.0-to-2.4.1` for an installation on 2.4.0; an installation still on 2.3.0
uses `fnctrl-update-2.3.0-to-2.4.1`, which also carries everything of 2.4.0 (read the 2.4.0 notes below first).
Verify: on Customers, search one customer and open "⋯": Verify and Deactivate are fully visible.

---

## 2.4.0

**2.4.0** is a MINOR release on top of 2.3.0 (see `CHANGELOG.md`). Package: `fnctrl-update-2.3.0-to-2.4.0`. It
requires exactly **2.3.0**, has **no SQL migration and no new permission**. Apply it with Method A below. An
installation still on 2.2.3 applies `fnctrl-update-2.2.3-to-2.3.0` first (the 2.3.0 section below).

Behaviour changes to know before installing:
- **Logins are never reused.** A login in use, or one that belonged to a deleted user, cannot be given to another
  user. Screens show the person's display name; the login appears on hover.
- **Shipment number prefix** in General Settings must be 1 to 4 capital letters (the setup wizard already required
  it). An installation whose saved prefix breaks this rule keeps it until someone saves General Settings.
- **Error summary.** Requests that end in "temporarily unavailable" are counted in `storage/logs/error-summary.json`
  (created on the first error; `storage/` must stay writable, as before). The total, the time and a short scrubbed
  description of the last error (no paths, quoted values, e-mail addresses or long numbers) are sent with the online
  licence check to fnAdmin. Full details stay in the PHP error log.
- The package deletes four files nobody uses: `app/core/migration_journal.php`,
  `tests/v161_migration_journal_test.php`, `tests/browser-legacy/*` and `public/assets/img/apple-touch-icon.png`.

Verify after the upgrade:
- Footer shows `fnCtrl v2.4.0`; the update-database page shows no pending migration (still 30 applied).
- General Settings → **System health** has the new line "Unexpected errors" ("None recorded" on a healthy site).
- New CMR: street and postcode/city show the required marker; a customer with a postcode such as `111 51 Stockholm`
  keeps it whole on the CMR preview.
- History shows names instead of logins.

---

## 2.3.0

**2.3.0** is a MINOR release on top of 2.2.3 (see `CHANGELOG.md`). Package: `fnctrl-update-2.2.3-to-2.3.0`. It
requires exactly **2.2.3** and contains **one SQL migration, `029_security_hardening.sql`**, and **one new
permission, `loading.manual_entry`**. Apply it with Method A below (the updater runs migration 029 after the files),
or Method B followed by the update-database page. An installation still on 2.2.2 applies
`fnctrl-update-2.2.2-to-2.2.3` first (the 2.2.3 section below), then this package.

What migration 029 does (additive, safe to re-run):
- adds `users.totp_failed` and `users.totp_locked_until` (defaults; existing rows untouched);
- on an installation that already has users, sets `client_ip_header = cf-connecting-ip`, so the client address is
  read exactly as before (see "Behaviour changes" below);
- copies every `loading.confirm` grant (roles and user overrides) to `loading.manual_entry`, so nobody loses manual
  pallet entry;
- removes the orphan `admin.label_test` permission rows.

Behaviour changes to know before installing:
- **Client address behind a proxy.** The `CF-Connecting-IP` header is now used only when "Behind Cloudflare" is ticked
  in General Settings → System. The migration ticks it for existing installations. If the site is **not** behind
  Cloudflare, untick it after the upgrade: a direct client could otherwise choose the address used for lockouts and
  the audit log. Check with your hosting/vhost configuration which header carries the real client address.
- **Manual pallet entry** is a separate permission. Remove `loading.manual_entry` from roles that must scan labels.
- **Passwords** are rehashed with Argon2id at each user's next sign-in (automatic). Passwords longer than 128
  characters are no longer accepted when set.
- **2FA lock**: 10 wrong codes lock two-step verification for that user for 15 minutes.
  `php bin/fncontrol-2fa-reset.php <login>` clears it.
- **Backups**: database dumps made by the updater are pruned after the retention (General Settings → System,
  default 30 days; the newest three are always kept). Downloading one needs the Admin role and the password. To
  encrypt them, run `php bin/fncontrol-backup-key.php` **on your own computer**, keep the private key file there, and
  paste the public key in General Settings → System. Restore with `bin/fncontrol-backup-decrypt.php` (see
  `ROLLBACK.md` §4).
- **Licence cron**: while `bin/fncontrol-license-check.php` runs from cron, pages no longer call the licence server.
- **Outbound** lists the 300 oldest pending shipments; use its search for the others.

Optional new cron job (daily fnCtrl backup, see `INSTALL.md` §7):

    40 2 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-backup.php >/dev/null 2>&1

Verify after the upgrade:
- Footer shows `fnCtrl v2.3.0`; the update-database page shows no pending migration and lists
  `029_security_hardening.sql`.
- General Settings → **System health** shows green or amber lines only, each amber line says what to do.
- `https://<site>/health.php` answers `{"status":"ok"}`.
- Switch the language to Português and to Nederlands: History, the shipment page and messages show no English (CMR
  and labels stay English by design).
- Open a pending shipment: *Scan pallets* is shown (with `loading.confirm`); on a loaded one, *Revert loading*.
- Roles: `loading.manual_entry` appears in the role matrix and is granted wherever `loading.confirm` was.

---

## 2.2.3

**2.2.3** is a code-only patch on top of 2.2.2 with the fixes from the 2.2.2 functional audit and phase 1 of the 2.2.2
security review (see `CHANGELOG.md`). Package: `fnctrl-update-2.2.2-to-2.2.3`. It requires exactly **2.2.2**, contains
**no SQL migration** and **no new permission**, and is applied the same way as 2.2.1 (Method A below, or Method B
without the update-database step). An installation still on 2.2.1 applies `fnctrl-update-2.2.1-to-2.2.2` first (the
2.2.2 section below), then this package.

Behaviour changes to know before installing:
- **Admin 2FA now fails closed.** When "Require two-step verification for admins" is on and the server cannot read
  its 2FA keys (PHP `sodium` missing, `storage/secrets` unreadable), admin sign-in is refused instead of continuing
  with the password alone. Before installing, make sure no "cannot store 2FA keys" warning appears in the admin
  screens (on a server where admins already use 2FA, it does not). Emergency opt-out, server operator only: add `'admin_2fa_fail_open' => true,` under
  `'app'` in `config.php`, sign in, fix the key storage, then remove the line again.
- **Changing that 2FA requirement** now needs an Admin and their password (General Settings → System).
- **Changing your own password** signs you out everywhere else.
- **Non-admin user managers** (a custom role with `admin.users`) can no longer assign roles carrying `admin.*`
  permissions or manage users who hold them. Admins are not affected.

---

## 2.2.2

**2.2.2** is a patch on top of 2.2.1: CMR corrections without a reason (the history records what changed; planned
transport-only changes keep the revision and CMR date; saving without changes is refused), two opt-in permissions for
choosing another responsible user (New CMR, and "Loaded by" in Outbound and on the scan confirmation), and the
Outbound layout fixes (scanned count beside the checkbox; compact cards at 900–1199px). Package:
`fnctrl-update-2.2.1-to-2.2.2`. It requires exactly **2.2.1**. An installation still on 2.2.0 applies
`fnctrl-update-2.2.0-to-2.2.1` first (the 2.2.1 section below), then this package.

**2.2.2 contains one new SQL migration: `028_assign_responsible_permissions.sql`.** It only inserts two permission
rows per non-admin role, denied (`INSERT IGNORE`, re-runnable); no table or column changes. The signed updater
(Method A) runs it itself after the new files are verified and after a database dump; with a manual copy (Method B)
run it from the update-database page **before** leaving maintenance mode. Until it has run, the new permissions are
still denied for non-admin roles by `permission_default()`, so nothing changes for Operator or Viewer either way.

---

## 2.2.1

**2.2.1** is a CSS-only patch on top of 2.2.0 (Outbound: the scanned count under the selection box lines up on every
row). Package: `fnctrl-update-2.2.0-to-2.2.1`. It requires exactly **2.2.0**, contains **no SQL migration**, and is
applied the same way as 2.2.0 (Method A below, or Method B without the update-database step). An installation still on
2.1.3 applies `fnctrl-update-2.1.3-to-2.2.0` first (the 2.2.0 section below), then this package.

---

## 2.2.0

One package is built for 2.2.0: `fnctrl-update-2.1.3-to-2.2.0`. The update engine (format 2 manifests) checks the
package against the installed tree's file hashes and refuses to apply unless the installed version is exactly
**2.1.3**.

| Installed version | What to apply |
|---|---|
| 2.1.3 | `fnctrl-update-2.1.3-to-2.2.0` |
| **2.1.1** (production) | First `fnctrl-update-2.1.1-to-2.1.3` (see the 2.1.3 section below), then `fnctrl-update-2.1.3-to-2.2.0` |
| 2.1.2 | First `fnctrl-update-2.1.2-to-2.1.3`, then `fnctrl-update-2.1.3-to-2.2.0` |

Confirm what is installed with `cat VERSION` and the System update page's integrity check before you start. For a
new server, use `INSTALL.md`.

**2.2.0 contains one new SQL migration: `027_shipment_planned_transport.sql`.** It adds four NULL-able columns to
`shipments` (`planned_pickup_date`, `planned_driver_name`, `planned_truck_plate`, `planned_trailer_plate`). It is
purely additive: no existing column, row or index is changed. The signed updater (Method A) runs it itself, right
after the new files are verified and after a database dump; with a manual copy (Method B) you run it from the
update-database page **before** leaving maintenance mode.

The current, release-independent procedure is `FNCTRL_UPGRADE_AND_ROLLBACK_GUIDE.md`. The sections below, from
"Before you start" to "Known limits of this upgrade", are the original 2.2.0 procedure, kept for reference.

## Before you start

1. Choose a quiet time, outside an active loading window. Users must not be saving shipments during the upgrade.
2. Make a **database backup** now, outside the server. The updater (and the update-database page) also writes a
   gzip dump to `storage/backups/` before it runs the migration, but that dump stays on the same server.
3. Copy `config.php`, the whole `storage/secrets/` folder (especially `totp.key`), and `storage/uploads/` to an
   offline location. Treat these copies as secrets.
4. Record the current version (footer shows "fnCtrl v2.1.3") and the SHA-256 of the signed package you will install.
5. Tell users that the system will be in maintenance mode.

## Method A — signed update from the admin screens (recommended)

The built-in updater (System update page) accepts a ZIP only when its manifest is signed with the product key
(`product_update_public_keys()` in `app/core/product.php`). A package that is not signed by the supplier is refused.

1. Obtain the signed 2.2.0 package from the supplier. The signature is created with the supplier's own key
   (`bin/fncontrol-update-sign.php`), which is never stored on the server or in this repository.
2. Log in as an admin. Open the System update page (route `system-update`) and upload the ZIP. The updater validates
   the manifest, the signature, and every file's SHA-256 before it changes anything.
3. Confirm with the admin password. The updater turns on maintenance mode, checks the installed tree against the
   package's `base`, replaces the changed files with a verified backup of each original, verifies the deployed files,
   dumps the database and runs migration `027_shipment_planned_transport.sql`, and records the result. If the
   migration fails, the files stay deployed, maintenance mode stays on and the error names the database dump: do not
   leave maintenance mode; see `ROLLBACK.md`.
4. If the updater reports a warning about the integrity baseline (CHECKSUMS), read it before you continue. Warnings
   are not failures, but record them.
5. Open the update-database page. It must show **no pending migration** and list
   `027_shipment_planned_transport.sql` as applied. If anything is pending, stop and compare against
   `sql/migrations/` in this repository before running it.
6. Leave maintenance mode from the System update page (it asks for the admin password again).

With a manual copy, until migration 027 has run, 2.2.0 keeps working without the new columns: the four optional inputs are not shown
on the New CMR form and the Outbound list shows "—" as planned pickup. Nothing typed is lost, because there is
nothing to type yet.

## Method B — manual copy (only if Method A cannot run)

Use this only with a package whose SHA-256 matches the value published with the release, and only after you have made the backups above.
A manual copy **skips the updater's signature check and its file-level backup**, so be careful.

    cd /home/<site-user>/htdocs/<site>
    # 1. Turn on maintenance mode (manual toggle on the System update page, route `system-update`) and confirm no session is active.
    # 2. Keep the old tree:
    cp -a /home/<site-user>/htdocs/<site> /home/<site-user>/htdocs/<site>-backup-$(cat VERSION)
    # 3. Copy the release files over the tree. Do NOT copy config.php or anything under storage/.
    #    Replace: app/ bin/ lang/ sql/ public/ data/ docs/ and the root files listed in INSTALL.md section 3.
    # 4. Make sure storage/ and config.php are untouched:
    sha256sum config.php
    # 5. Check the files are readable by the PHP user, and that the release files are the expected version:
    cat VERSION        # must print 2.2.0
    php -l app/core/bootstrap.php
    # 6. Open the update-database page, run migration 027, then leave maintenance mode.

Then go to step 5 of Method A.

## Verify after the upgrade

- The footer shows `fnCtrl v2.2.0`. The update-database page shows no pending migration.
- New CMR: the CMR date is shown read-only with today's date ("Set automatically on save."). Below the planned
  carrier there are four optional fields: Planned pickup date, Driver name, Truck plate, Trailer plate.
- Create a test shipment with those fields filled in. The shipment details list them; the printed CMR is unchanged
  (boxes 4 and 21 show today's date, box 23 is blank as before, nothing new is printed).
- Correct that shipment: its CMR date becomes the date of the correction, and the history shows the change.
- Outbound: the Planned pickup column shows the date; the planned driver and plates appear under the carrier; on the
  scan page, the truck plate of the confirmation form is pre-filled from the planned truck plate.
- Search by the driver name or a plate finds the shipment.
- Login, 2FA, label PDFs, the licence page and cron behave as before.
- Admin → What's new shows the 2.2.0 entries.

## What this upgrade adds

- **Planned transport details (optional).** Planned pickup date, driver name, truck plate and trailer plate can be
  entered when a CMR is created or corrected. None is required. They are planning data only: **they are not printed
  on the CMR** and they do not replace what is recorded at loading confirmation (actual carrier, truck plate).
  Plates are stored upper-case. They appear in the shipment details, the Outbound list, the history and the search.
- **Automatic CMR date.** The CMR date (boxes 4 and 21 of the printed CMR) is no longer chosen in the form. It is set
  by the server to the installation's local date when the CMR is created, and to the date of the correction when a
  valid correction is saved. A reprint without changes keeps the stored date. The exact times remain in
  `printed_at`, `last_change_at` and the history, as before.

No new permission: the fields follow the existing New CMR (`shipments.create`) and correction
(`shipments.correct`) permissions. Driver names are personal data and follow the same retention as the rest of the
shipment record.

## Known limits of this upgrade

- Shipments created before 2.2.0 have no planned details; they show nothing (details) or "—" (Outbound).
- Existing CMR dates are not changed by the upgrade. A CMR created before 2.2.0 keeps its stored date until it is
  corrected.
- Analytics and the CSV exports do not include the planned details in this release.
- If your installation has a local customisation to a file this package replaces, the updater's per-file hash check
  flags it as locally modified; resolve it by hand rather than overwriting the customisation.

## Previous upgrades (historical)

**2.1.1 / 2.1.2 → 2.1.3 (historical):** two packages, `fnctrl-update-2.1.1-to-2.1.3` (also carries the 2.1.2 fixes)
and `fnctrl-update-2.1.2-to-2.1.3`; no migration. Fixes: pallet scan with hyphenated shipment numbers
(`pallet_scan_parse()`), installer `--demo` (`cmr_date` in `install_demo_data()`), and the product name fnCtrl in
the interface (internal identifiers unchanged). Verify: footer `fnCtrl v2.1.3`, hyphenated pallet codes scan, CMR
and label PDFs print.

**2.1.1 → 2.1.2 (historical):** CSS fix (`.carrier-address{display:block}`) and the Analytics "By status" footnote
wording (`report_status_formula`), no migration. Included in the 2.1.1 → 2.1.3 package.

The following covers the 1.7.3 → 1.8.0 upgrade and is kept for reference; it does not apply to an installation
already on 1.8.0 or later. See `docs/RELEASE_COMPATIBILITY.md` for the full table of supported upgrade paths
between historical versions.

**Known documentation gap (as of 1.8.0):** this section was last rewritten for the 1.7.0 → 1.7.1 upgrade and was
not updated when 1.7.2 or 1.7.3 shipped (confirmed by this project's own git history). If you are upgrading from
1.7.0 or 1.7.1, there is no dedicated, verified upgrade document for the intermediate hops in this repository —
do not assume a procedure for them from this file. Contact the supplier for the 1.7.1→1.7.2 and 1.7.2→1.7.3
packages and any instructions specific to them before proceeding.

1.8.0 contained one new SQL migration, `023_shipment_create_attempts.sql` (purely additive — a new table, no
change to any existing table or column), and added two features: dark mode (Settings → Appearance; a
browser-side `localStorage` preference, no schema change) and shipment-creation idempotency (a one-time token
claimed in the same transaction as the shipment write, to stop a double-click or a dropped-connection resubmit
from creating two shipments). It contained no security fix. `shipment_create_attempts` has no automatic
retention/cleanup; rows accumulate but have no effect on shipment creation or numbering, since each row is keyed
by a one-time token that is never reused once consumed — this is tracked as a known follow-up, see
`docs/RELEASE_COMPATIBILITY.md`.

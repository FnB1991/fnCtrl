# fnCtrl — rollback

Rollback is never automatic against production data. Every step below is run by a person, after reading it.

## 2.13.0 → 2.12.1

Files only: 2.13.0 has no migration. Use "rollback latest files" on the System update page. The settings it may have
written (`install_key`, `license_register_*`) are ignored by 2.12.1 and can stay. An installation that received its
licence through the registration keeps it (it is an ordinary signed licence).

2.13.0 added `app/core/license_register.php`. "Rollback latest files" removes files the update created. On the manual
path (section 2), delete that file yourself after copying the 2.12.1 files back.

## 2.12.1 → 2.12.0

Files only: 2.12.1 has no migration. Use "rollback latest files" on the System update page.

- 2.12.1 added `app/core/cache.php`. "Rollback latest files" removes it. On the manual path (section 2), delete it
  yourself, otherwise the integrity check reports an unknown file. The folder `storage/cache/` can stay; 2.12.0 does not
  read it.
- Passwords re-hashed by 2.12.1 at sign-in (Argon2id, 19 MiB, t=2) still verify in 2.12.0. Nobody has to reset a password.
- The licence-check cron goes back to starting at second 0 of each minute (no per-installation offset).

## 2.12.0 → 2.11.3

Files only: 2.12.0 has no migration and writes nothing new to the database. Use "rollback latest files" on the System
update page. Scans recorded with 2.12.0 stay valid; a shipment that was in progress keeps its scanned pallets.

## 2.11.3 → 2.11.2

Files only: use "rollback latest files" on the System update page. **Leave the database as it is.** Migration 032 only
widened `scan_events.sh_expected` to `VARCHAR(1024)`; 2.11.2 works with the wider column, and existing scan records
(including the longer SH lists of combined sessions recorded by 2.11.3) stay readable. Do not narrow the column back
to `VARCHAR(32)`: in strict mode that statement fails on any longer value, and without strict mode it would cut the
audit trail. After a rollback, combined sessions of three or more shipments work (the column is wide) but the 30-shipment
limit and the new error messages are gone, and `schema_migrations` still lists 032, which 2.11.2 ignores.

## 2.11.2 → 2.11.1

Files only: 2.11.2 has no migration and writes nothing new to the database. Use "rollback latest files" on the System
update page. The integrity baseline returns to the one 2.11.1 had (none, on an installation that was never updated).

## 2.11.1 → 2.11.0

Files only: 2.11.1 has no migration and writes nothing new to the database. Use "rollback latest files" on the System
update page. An installed phone app keeps the `fnctrl-static-v2` cache until 2.11.0's service worker replaces it; this
only affects the offline notice.

## 2.11.0 → 2.10.1

Files only: 2.11.0 has no migration. Use "rollback latest files" on the System update page. What stays in the
database is harmless to 2.10.1:
- API tokens created by 2.11.0 carry the scope strings `shipments:own` or `shipments:read-all`. 2.10.1 ignores them,
  so after a rollback **every token reads and cancels every API order again** (2.10.1 behaviour). Revoke tokens that
  must not see other tokens' orders, or stay on 2.11.0.
- Rows in `login_attempts` with the login `:password-reset` or `:pod` and `success=1`: 2.10.1 never reads them; privacy
  housekeeping deletes them after 30 days.
- The setting `license_offline_mail` is not read by 2.10.1.
- Webhook deliveries claimed by 2.11.0 (`next_attempt_at` up to 10 minutes ahead) are sent by 2.10.1 when due.
- Trusted-proxy ranges in CIDR notation are ignored by 2.10.1 (it accepts exact addresses only): list exact proxy
  addresses before rolling back, or sign-in throttling and audit addresses use the proxy address.
- Loading photos removed by the 365-day retention do not come back.

## 2.10.1 → 2.10.0

Files only: 2.10.1 has no migration. Use "rollback latest files" on the System update page. Nothing in the database
needs undoing: a user's language saved by the 2.10.1 page is the same `users.language` column 2.10.0 writes. Files
archives that 2.10.1 already removed (older than 14 days) do not come back; 2.10.0 applies its own retention again.
Backups written by 2.10.1 are format 2 and restore with the 2.10.0 tool.

## 2.10.0 → 2.9.3

Files only: 2.10.0 has no migration. Use "rollback latest files" on the System update page. The setting
`backup_include_files` stays in `settings` and is ignored by 2.9.3. Backups written by 2.10.0 (format 2) restore with
plain `mysql` too; keep a copy of `bin/fncontrol-restore.php` from 2.10.0 if you want the checks after a rollback.

## 2.9.3 → 2.9.2

Files only: 2.9.3 has no migration. Use "rollback latest files" on the System update page.

## 2.9.2 → 2.9.1

Files only: 2.9.2 has no migration. Use "rollback latest files" on the System update page.

## 2.9.1 → 2.9.0

Files only: 2.9.1 has no migration. Use "rollback latest files" on the System update page.

## 2.9.0 → 2.8.3

Files: "rollback latest files" on the System update page. Migration 031 is additive and stays: 2.8.3 ignores the new
tables and columns, so no database restore is needed. Before rolling back, switch off proof of delivery and loading
photos (General Settings) so no new records are made; they are kept and reappear after a new 2.9.0 update. If the
licence already names the module `pod` or `api`, 2.8.3 refuses it: issue a licence without those modules first.
Uploaded files stay in `storage/shipment-files/`.

## 2.8.3 → 2.8.1 / 2.8.2

Files only: 2.8.3 has no migration. Use "rollback latest files" on the System update page. Do not roll back to 2.8.2
(every page except sign-in fails there).

## 2.8.2 → 2.8.1

Files only: 2.8.2 has no migration. Use "rollback latest files" on the System update page.

## 2.8.1 → 2.8.0

Files only: 2.8.1 has no migration. Use "rollback latest files" on the System update page.

## 2.8.0 → 2.7.2

Files first: "rollback latest files" on the System update page. The migration 030 stays: 2.7.2 does not read the new
columns and tables, so they are harmless and are reused when 2.8.0 is installed again. Before the rollback, switch the
API off (General Settings › API) so the other system stops sending; orders still waiting in Incoming orders are not
shown by 2.7.2 (they remain in `api_inbound`). Password links already sent stop working. To remove 030 completely
(not needed), restore the CloudPanel backup taken before the update.

## 2.7.2 → 2.7.1

Files only: 2.7.2 has no migration. Use "rollback latest files" on the System update page. Countries saved by 2.7.2
keep their full English name (2.7.1 prints them as stored, which is the same text); the setting
`cmr_sh_preprinted_prefix` is ignored by 2.7.1 (it always removes two letters again). If
`bin/fncontrol-country-check.php --apply` was run, its changes stay; they are listed in History.

## 2.7.1 → 2.7.0

Files only: 2.7.1 has no migration. Use "rollback latest files" on the System update page. The stored check details
may keep the `updates` flag; 2.7.0 ignores it.

## 2.7.0 → 2.6.0

Files only: 2.7.0 has no migration. Use "rollback latest files" on the System update page. The setting
`update_offer` stays in the database; 2.6.0 does not read it, and 2.7.0 overwrites it at the next licence check.

## 2.6.0 → 2.5.0

Files only: 2.6.0 has no migration. Use "rollback latest files" on the System update page (section 1). What stays
behind is harmless to 2.5.0:
- the settings row `cmr_default_goods`, if an administrator set it (2.5.0 ignores it);
- the three removed font files (`Inter-Thin`, `Inter-ExtraLight`, `Inter-Light`) are restored by the file rollback;
  2.5.0 never loaded them.
Lock names after a rollback: 2.5.0 uses the unscoped names again. The rollback rewrites the files, so their change
time is new: a 2.6.0 request still finishing also takes the unscoped names during that time. Upgrading again later
opens the 24-hour window again for the same reason. With OPcache `validate_timestamps=0`, reload PHP-FPM after the
rollback.
Integrity baseline: the rollback restores `CHECKSUMS-2.5.0.sha256` as the active baseline, so the Integrity page
compares against 2.5.0 again.

## What can be rolled back, and how

| Layer | Rollback available in 2.2.0 | How |
|---|---|---|
| Application files | Yes, from the built-in updater | System update page (route `system-update`): "rollback latest files", with the admin password. It restores the files the last update replaced, from the verified copies it made. |
| Application files (manual upgrade) | Yes, if you kept the old tree | Method B in `UPGRADE.md` made `<site>-backup-<previous-version>`. Stop the site, move the new tree aside, put the old one back. |
| Database schema | **One new migration in 2.2.0: `027_shipment_planned_transport.sql`** (four NULL-able `shipments` columns for the optional planned transport details). Before it: `024`–`026` (1.9.0) and `023` (1.8.0) — all additive. | See "Database schema (migrations 023–027)" below. Rolling back the application files does **not** by itself undo a migration; leaving `027` in place under 2.1.3 files is safe. |
| Database data | Only by restoring a backup | See "Database restore" below. This loses every change made after the backup. |
| `config.php` | Not changed by an update | Keep the copy you made before upgrading. |
| TOTP key (`storage/secrets/totp.key`) | Not changed by an update | Restore only together with the database that holds the matching secrets. |
| Dark-mode choice (`localStorage`, key `fnctrl-theme`) | Not applicable | Stored per browser, not per account or in the database. Rolling the application files back to an earlier release removes or changes the Appearance control depending on the target version, but does not and cannot "roll back" a browser's own `localStorage` — the key is simply read differently by the older code. No action needed. |

## 1. Roll back the application files (signed update path)

1. Turn on maintenance mode (manual toggle on the System update page).
2. Make a fresh database backup first. Rollback should not destroy data entered since the update.
3. On the System update page, choose the rollback action and confirm the admin password.
4. Check `VERSION`: it must show the previous version.
5. Check the footer shows the previous version. Leave maintenance mode, then test login and one shipment.

If the updater reports an incomplete rollback, do not run it again. Keep maintenance mode on, and read the report file
in `storage/updates/` before you change anything. Contact the supplier with that report.

## 2. Roll back the application files (manual path)

    # Maintenance mode on. Fresh database backup first.
    mv /home/<site-user>/htdocs/<site> /home/<site-user>/htdocs/<site>-failed-<new-version>
    mv /home/<site-user>/htdocs/<site>-backup-<previous-version> /home/<site-user>/htdocs/<site>
    # Restore config.php and storage/ from the copies you took before the upgrade if they were touched.
    # Check the version, then leave maintenance mode.

Keep `<site>-failed-<new-version>` until the rollback is confirmed. Delete it only after a successful run.

## 3. Database schema (migrations 023–027)

This section covers only the migrations that are new relative to 1.7.3 — it is not a general statement that every
historical migration in `sql/migrations/` is individually reversible; most are not covered here and should not be
assumed to be.

Rolling back the application files (sections 1–2) does **not** by itself touch the database. If a migration newer
than the version you are rolling back to has already run, its tables/columns stay in the database after a
files-only rollback. This is generally **safe to leave in place** for every migration listed below, because each
one is additive and the older code simply does not reference the new table or column — but the exact scope
differs per migration, so treat "safe to leave" as per-migration, not blanket.

- **`023_shipment_create_attempts.sql`** (1.8.0): adds `shipment_create_attempts`. Purely additive
  (`CREATE TABLE IF NOT EXISTS`, no `ALTER` on any existing table). Inert once the 1.8.0+ files are gone — nothing
  reads or writes it.
- **`024_saved_filters.sql`**, **`025_shipments_analytics_indexes.sql`**, **`026_reports_permissions.sql`** (1.9.0):
  `024` adds a new `saved_filters` table; `025` adds indexes only (`shipments.loaded_at`, `shipments.loaded_carrier`
  — no new column, no data change); `026` adds the `reports.view`/`reports.export` permission rows. All three are
  additive and specific to the Analytics module (`/reports`); code from before 1.9.0 does not reference any of
  them.

If you want to remove one of these anyway (for example, to keep an older database byte-for-byte clean), each
migration has its own exact procedure below — they are **not** interchangeable: `023`/`024` drop a table, `025`
drops two indexes, and `026` deletes specific permission rows. In every case:

- Make a **verified** database backup first (confirm the dump file exists and is non-empty before proceeding —
  this is a schema or permissions change, not something to undo from memory).
- Do the work in maintenance mode, or in an equivalent operational window where you are certain no user session is
  active against the affected table.
- Before running anything, query the current state of what you are about to remove (commands given per migration
  below) so you know exactly what is there, not just what the migration originally inserted.
- Rolling back the **application files** (sections 1–2) and rolling back the **database schema** (this section)
  are two independent actions. Reverting the files never reverts the database by itself, and reverting one of
  these migrations never reverts the files — do only the one you actually need.
- This section does not imply that every historical migration in `sql/migrations/` is reversible in this way; it
  covers only these five.

### 023 — `shipment_create_attempts`

The lock check below is **specific to this migration only**, because `shipment_create_attempts` is written during
shipment creation under the same named lock the shipment-write code already uses
(`cmr_shipment_write`, see `app/core/shipments.php`). It does not apply to, and verifies nothing about, migrations
024, 025 or 026 below — each of those touches a different table with no relationship to this lock.

1. Turn on maintenance mode. Make a fresh, verified database backup first.
2. Confirm no current process still has the table open: `SELECT GET_LOCK('cmr_shipment_write',5);` should return
   `1` immediately from a `mysql` client, confirming nothing is mid-write.
3. `DROP TABLE shipment_create_attempts;`
4. Also remove its row from `schema_migrations`: `DELETE FROM schema_migrations WHERE version='023_shipment_create_attempts.sql';`
   — otherwise a future re-upgrade will skip re-creating the table, believing it was already applied.
5. Leave maintenance mode, then test login and one shipment.

Purely additive (`CREATE TABLE IF NOT EXISTS`, no `ALTER` on any existing table). The foreign key it adds
(`shipment_create_attempts.sh → shipments.sh`) is `ON DELETE SET NULL` and lives entirely on this table's own
side, so dropping it never risks data in `shipments`.

### 024 — `saved_filters`

1. Turn on maintenance mode. Make a fresh, verified database backup first.
2. Check what is actually stored before deleting it: `SELECT user_id, name, created_at FROM saved_filters;` — these
   are user-created, per-user convenience data (saved Analytics filter combinations); review whether anyone
   actually has rows worth keeping a copy of before you proceed.
3. `DROP TABLE saved_filters;`
4. Also remove its row from `schema_migrations`: `DELETE FROM schema_migrations WHERE version='024_saved_filters.sql';`
5. Leave maintenance mode.

Purely additive (`CREATE TABLE IF NOT EXISTS`, no `ALTER` on any existing table). Its foreign key
(`saved_filters.user_id → users.id`) is `ON DELETE CASCADE` and lives entirely on this table's own side — dropping
`saved_filters` never risks data in `users` or anywhere else.

### 025 — `shipments.idx_ship_loaded_at` / `shipments.idx_ship_loaded_carrier`

Verified directly against `sql/migrations/025_shipments_analytics_indexes.sql`: it runs
`ALTER TABLE shipments ADD INDEX IF NOT EXISTS idx_ship_loaded_at (loaded_at), ADD INDEX IF NOT EXISTS
idx_ship_loaded_carrier (loaded_carrier);` — two secondary indexes on the existing `shipments` table, no new
column and no new table. The migration's own file carries the matching rollback comment, reproduced here:

1. Turn on maintenance mode, or confirm you are doing this outside an active loading window (`shipments` is a live
   table). Make a fresh, verified database backup first.
2. Confirm the indexes exist and get their current definition: `SHOW INDEX FROM shipments WHERE Key_name IN
   ('idx_ship_loaded_at','idx_ship_loaded_carrier');`
3. `DROP INDEX idx_ship_loaded_at ON shipments;`
4. `DROP INDEX idx_ship_loaded_carrier ON shipments;`
5. Also remove its row from `schema_migrations`: `DELETE FROM schema_migrations WHERE version='025_shipments_analytics_indexes.sql';`
6. Leave maintenance mode.

Dropping a secondary index never deletes or changes any row's data — this only affects query performance, never
correctness. Do **not** drop `idx_ship_customer` or any index backing `fk_ship_customer`: that one is not from
this migration (the migration's own comment explains it was deliberately left out, since InnoDB already requires
and auto-creates an index for that foreign key) and dropping it would be an unrelated, unapproved schema change.

### 026 — `role_permissions` (`reports.view`, `reports.export`)

Verified directly against `sql/migrations/026_reports_permissions.sql`: it runs, for every role except `admin`,
`INSERT IGNORE INTO role_permissions(role_key,perm,allowed) SELECT `key`, 'reports.view', 0 FROM roles WHERE `key`
<> 'admin';` and the same for `'reports.export'` — i.e. it only ever inserts rows with `allowed=0` for non-admin
roles, using `INSERT IGNORE` so it never overwrites a row that already existed.

**This one does not have a clean, fully safe rollback**, and that needs to be understood before running anything:
`role_permissions` has no column recording when or how a row was set (schema: `role_key, perm, allowed`, primary
key `(role_key, perm)` — see `sql/schema.sql`). Once this migration runs, there is **no way to tell, from the
database alone, which `reports.view`/`reports.export` rows still hold the value this migration inserted and which
were later changed** — for example, if an admin used the Users/Roles screen afterward to deliberately grant
`reports.view` to Operator, that change is stored in the exact same row, with the exact same `(role_key, perm)`
key, as the one this migration created. A blanket delete cannot distinguish the two.

1. Turn on maintenance mode, or confirm no one is actively editing role permissions. Make a fresh, verified
   database backup first.
2. **Before deleting anything**, capture the current state: `SELECT role_key, perm, allowed FROM role_permissions
   WHERE perm IN ('reports.view','reports.export');` — save this output. Compare it against what you expect from
   this migration alone (every non-admin role, `allowed=0`). If any row shows `allowed=1`, or a role you did not
   expect, someone has changed it since — rolling back will silently remove that deliberate change along with the
   migration's own rows, since the two are indistinguishable in storage.
3. If you have confirmed no row was independently modified (all non-admin rows show `allowed=0`, matching what the
   migration inserted), remove only these two permissions' rows:
   `DELETE FROM role_permissions WHERE perm IN ('reports.view','reports.export');`
4. If any row *was* independently modified and you still need to roll back, do not run the blanket delete above —
   instead delete only the specific `(role_key, perm)` rows that match the migration's original values, keeping
   the ones that were changed on purpose, or restore the correct values by hand from your backup and the list you
   captured in step 2.
5. Also remove its row from `schema_migrations`: `DELETE FROM schema_migrations WHERE version='026_reports_permissions.sql';`
6. Leave maintenance mode.

Removing these rows does not break anything by itself: `permission_default()` in `app/core/auth.php` already
returns `false` for any `reports.*` permission for a non-admin role when no row exists, so the application's
behaviour after this rollback is the same as before the row existed — denied by default for non-admin. The
Analytics module's licence gate (`license_perm_allowed()`) is unrelated to this table and is not affected either
way.

### 027 — `shipments` planned transport columns (2.2.0)

Verified directly against `sql/migrations/027_shipment_planned_transport.sql`: four `ALTER TABLE shipments ADD COLUMN
IF NOT EXISTS` statements, for `planned_pickup_date DATE NULL`, `planned_driver_name VARCHAR(100) NULL`,
`planned_truck_plate VARCHAR(40) NULL` and `planned_trailer_plate VARCHAR(40) NULL`. No existing column, row or index
is changed.

**Leaving it in place is the recommended rollback.** 2.1.3 code writes explicit column lists and ignores these columns
when it reads a row, so a files-only rollback to 2.1.3 keeps working with them present. Dropping them **deletes every
planned pickup date, driver name and plate entered since the upgrade**; do it only if that is really intended:

1. Turn on maintenance mode, or work outside an active loading window (`shipments` is a live table). Make a fresh,
   verified database backup first.
2. Check what would be lost: `SELECT COUNT(*) FROM shipments WHERE planned_pickup_date IS NOT NULL OR
   planned_driver_name IS NOT NULL OR planned_truck_plate IS NOT NULL OR planned_trailer_plate IS NOT NULL;`
3. `ALTER TABLE shipments DROP COLUMN planned_trailer_plate, DROP COLUMN planned_truck_plate, DROP COLUMN planned_driver_name, DROP COLUMN planned_pickup_date;`
4. Also remove its row from `schema_migrations`: `DELETE FROM schema_migrations WHERE version='027_shipment_planned_transport.sql';`
5. Leave maintenance mode.

The automatic CMR date (also 2.2.0) is code only: after a rollback to 2.1.3 the form lets the user choose the date
again; dates already stored stay as they are.

### 029 — security hardening (2.3.0)

Verified against `sql/migrations/029_security_hardening.sql`: two `ALTER TABLE users ADD COLUMN IF NOT EXISTS`
(`totp_failed SMALLINT UNSIGNED NOT NULL DEFAULT 0`, `totp_locked_until DATETIME NULL`), one `settings` row
(`client_ip_header`, only when users exist), `loading.manual_entry` rows copied from `loading.confirm`, and the
removal of the orphan `admin.label_test` rows.

**Leaving it in place is the recommended rollback.** 2.2.3 code does not use the two new `users` columns, ignores the `client_ip_header` setting (it always trusts `CF-Connecting-IP` from the trusted proxies, which is
what the migration keeps), ignores `loading.manual_entry` (manual entry then follows `loading.confirm` again) and
never used `admin.label_test`. Nothing needs to be undone for a files-only rollback to 2.2.3.

Password hashes already upgraded to Argon2id keep working under 2.2.3 (`password_verify()` reads the algorithm from
the hash). Encrypted backups (`.fncb`) are not readable by 2.2.3's download page; decrypt them with
`bin/fncontrol-backup-decrypt.php` (§4).

### General notes

Each of the five migrations above is additive on its own terms (a new table, a new table, two new indexes, new
permission rows, or four new NULL-able columns), so none of them risks data in `shipments`, `shipment_refs`, `pallets`, `customers`, or `history`
directly. That said, as shown for `026`, "additive" does not automatically mean "the rollback is risk-free" once
other, unrelated changes have been made to the same table afterward — check before you delete, every time.

## 4. Database restore (last resort)

The complete backup and restore procedure, including the monthly rehearsal, is `FNCTRL_BACKUP_RESTORE_GUIDE.md`.

Use this only when data was damaged and the application rollback is not enough. A restore is run from the command
line by a person; there is no restore in the web interface (2.10.0).

### The backup set

The updater writes a backup before it applies migrations, so do the backup action on the update-database page and
the optional daily cron `bin/fncontrol-backup.php`. Since 2.10.0 each backup is a **set**:

    storage/backups/cmr-<kind>-YYYYMMDD-HHMMSS.sql.gz[.fncb]        the database dump
    storage/backups/cmr-<kind>-YYYYMMDD-HHMMSS.manifest.json        format, tables, row counts, triggers, SHA-256
    storage/backups/cmr-scheduled-YYYYMMDD-HHMMSS.files.tar.gz[.fncb]  daily only (setting on): photos, POD
                                                                        signatures and documents, label logo, and
                                                                        the 2FA key when the set is encrypted

`<kind>` is `before-migrations` or `scheduled`. Format 2 (2.10.0) is a consistent snapshot with the history triggers.
Format 1 (2.9.3 and older) has neither; the restore tool handles both.

When a backup public key is set (General Settings › System), the dump and files archive are encrypted (`.fncb`).
Decrypt them **on the computer that holds the private key**; the server never decrypts a backup:

    php bin/fncontrol-backup-decrypt.php /safe/place/fnctrl-backup.key cmr-scheduled-<stamp>.sql.gz.fncb
    php bin/fncontrol-backup-decrypt.php /safe/place/fnctrl-backup.key cmr-scheduled-<stamp>.files.tar.gz.fncb
    # writes the .sql.gz / .files.tar.gz next to it; a damaged or truncated file is refused (exit 8 for a bad dump)

Backups older than the retention (default 30 days) are removed automatically together with their manifest and files
archive; the newest three are always kept. Since 2.10.1 files archives are kept **14 days** (the newest files archive
is always kept, however old); the dump and manifest of the same set keep the normal retention. No retention runs
during maintenance. Copies you need for longer must be kept outside the server.

Since 2.10.1 the backup checks the free disk space before it writes the files archive. When there is not enough
(the referenced files, twice when encrypted, plus a margin), the dump is kept, the files archive is skipped, the
manifest and History record the reason, System health shows it as failed, and the cron job exits 2.

### Check a backup

    php bin/fncontrol-restore.php cmr-scheduled-<stamp>.sql.gz --verify-only

It reads the whole dump and checks the format, the end marker, and (with the manifest next to it) the SHA-256, tables,
row counts and triggers. Exit code 0 = OK. Do this on every off-site copy now and then.

### Rehearsal (recommended, production untouched)

Restore into a **separate, empty** database (create it in the hosting panel and give the fnCtrl database user rights
on it), and the files into an empty scratch folder:

    php bin/fncontrol-restore.php cmr-scheduled-<stamp>.sql.gz --target-db fnctrl_restore_test \
        --files cmr-scheduled-<stamp>.files.tar.gz --files-dir /tmp/fnctrl-restore-files

The tool refuses a target that has any table, restores, then validates: row counts against the manifest, no foreign
key orphans, history triggers present, migrations recorded. The report is written to
`storage/logs/restore-<stamp>-<random>.json`. Drop the rehearsal database afterwards.

### Real restore

1. Turn on maintenance mode (`storage/updates/maintenance.flag`). The tool refuses to restore into the database in
   `config.php` without it.
2. Take a new backup of the current (damaged) database and copy it off the server, so nothing is lost.
3. Make the target empty: either create a new empty database and point `config.php` at it after the restore, or (only
   after step 2) drop every table of the current database. The tool never drops or overwrites anything.
4. Copy the decrypted set to the server and restore:

       php bin/fncontrol-restore.php cmr-scheduled-<stamp>.sql.gz [--target-db <database>] \
           --files cmr-scheduled-<stamp>.files.tar.gz [--restore-secrets]

   `--files` puts photos and documents back under `storage/` (an identical file is skipped, a different file is never
   overwritten). `--restore-secrets` also puts back `storage/secrets/totp.key` when the archive holds it and no
   different key is there; the 2FA secrets in the dump only work with the matching key.
   The tool asks you to type `yes` before it writes (`--yes` skips the question).
5. Read the report. Exit code 0 = restored and validated; 1 = failed (the report says where, for example a damaged or
   encrypted file, or a backup made by a newer fnCtrl); 3 = refused before anything was written (target not empty,
   maintenance off, no connection). Since 2.10.1 a failed run can be retried at once with `--cleanup`: it drops the
   tables that run created (and only those), so the target is empty again. Without `--cleanup` the partly loaded
   tables stay for inspection; drop them before the next attempt.
6. Check the shipment files (see "Files after restoring an older backup" below) before you leave maintenance mode.
7. Open the update-database page: it should show no pending migrations (or the ones that follow the backup).
8. Leave maintenance mode, then test login, a shipment, and a photo or POD page. Delete the decrypted copies.

Since 2.10.1 rows are restored in batches of up to 1,000 rows per statement (200,000 rows in about 4 seconds on a test
machine, against about 30 seconds in 2.10.0). A failed batch leaves none of its rows.

### Files after restoring an older backup

The daily housekeeping moves shipment files that no database row refers to (older than one day) to quarantine,
`storage/shipment-files/.orphaned/<YYYYMMDD>/<YYYY>/<MM>/<file>`, and deletes quarantine folders after 30 days. It
never runs during maintenance (2.10.1). Two cases matter after a restore:

- **Files the restored database refers to, but which are not on disk** (for example they were quarantined while
  the damaged database had lost their rows). List them, still in maintenance mode:

      php bin/fncontrol-housekeeping.php --check-files

  Each "missing" line is a path under `storage/shipment-files/`. Look for it in quarantine and move it back without
  overwriting anything (run as the site user, from the installation folder):

      cd storage/shipment-files
      php ../../bin/fncontrol-housekeeping.php --check-files | sed -n 's/^  missing  //p' | while read -r rel; do
        src=$(ls -1d .orphaned/*/"$rel" 2>/dev/null | tail -n 1)
        [ -n "$src" ] && mkdir -p "$(dirname "$rel")" && mv -n "$src" "$rel" && echo "restored $rel"
      done

  Run `--check-files` again: what is still missing is not in quarantine either; take it from the files archive of
  the set (`--files`) or from an older hosting-panel backup.
- **Files newer than the backup** (photos and POD documents added after it): the restored database does not refer to
  them, so the first housekeeping run after maintenance moves them to quarantine. They stay there 30 days. Copy any
  you still need out of `.orphaned/` before then; they are no longer linked to a shipment.

Manual alternative for a format-2 dump: `gunzip -c <dump>.sql.gz | mysql --default-character-set=utf8mb4 -u <user> -p
<empty database>`. For a format-1 dump use the tool; by hand it needs foreign key checks off, a non-strict
`sql_mode`, utf8mb4, and the two history triggers from `sql/schema.sql` re-created afterwards.

### Limits of a database restore

- Everything entered after the backup is lost, including shipments, customer changes, and history events.
- The history table is append-only by trigger (`history_no_update`, `history_no_delete`). Format-2 dumps carry the
  triggers; for format-1 dumps the restore tool re-creates them. The tool checks that both exist after the restore.
- History IP addresses are stored truncated (IPv4 /24, IPv6 /64) at write time since 1.7.1, so a restored dump
  carries whatever precision was in effect when each row was written. A dump taken from a pre-1.7.1 database may
  still contain full IP addresses with no later cleanup (F-01, fixed going forward but not retroactively); handle
  the restored database under the privacy rules that apply to you.
- A backup contains personal data and password hashes. Treat the dump as confidential, and delete any copy you no
  longer need.

## 5. Things rollback does not undo

- Licence changes made on the supplier's server. The licence state comes from that server at the next check.
- Email or printed documents that left the system.
- Audit history entries (they are never removed by rollback, by design).

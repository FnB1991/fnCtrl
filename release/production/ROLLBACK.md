# fnControl — rollback

Rollback is never automatic against production data. Every step below is run by a person, after reading it.

## What can be rolled back, and how

| Layer | Rollback available in 1.8.0 | How |
|---|---|---|
| Application files | Yes, from the built-in updater | System update page (route `system-update`): "rollback latest files", with the admin password. It restores the files the last update replaced, from the verified copies it made. |
| Application files (manual upgrade) | Yes, if you kept the old tree | Method B in `UPGRADE.md` made `<site>-backup-<previous-version>`. Stop the site, move the new tree aside, put the old one back. |
| Database schema | **One additive migration in 1.8.0** (`023_shipment_create_attempts.sql`, a new table) | See "Database schema (migration 023)" below. Rolling back the application files does **not** by itself undo the migration. |
| Database data | Only by restoring a backup | See "Database restore" below. This loses every change made after the backup. |
| `config.php` | Not changed by an update | Keep the copy you made before upgrading. |
| TOTP key (`storage/secrets/totp.key`) | Not changed by an update | Restore only together with the database that holds the matching secrets. |
| Dark-mode choice (`localStorage`, key `fnctrl-theme`) | Not applicable | Stored per browser, not per account or in the database. Rolling the application files back to 1.7.3 removes the Appearance control from Settings, but does not and cannot "roll back" a browser's own `localStorage` — the key is simply no longer read. No action needed. |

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

## 3. Database schema (migration 023)

Rolling back the application files (sections 1–2) puts the 1.7.3 code back, but it does **not** touch the database.
If migration `023_shipment_create_attempts.sql` already ran, the `shipment_create_attempts` table stays in the
database after a files-only rollback. This is **safe to leave in place**: 1.7.3's code never references this
table, so its presence is inert — nothing reads or writes it once the 1.8.0 files are gone. There is no need to
roll back this migration just because the files were rolled back.

If you want to remove the table anyway (for example, to keep a 1.7.3 database byte-for-byte clean):

1. Turn on maintenance mode. Make a fresh database backup first (this is a schema change).
2. Confirm no 1.8.0 process still has the table open: `SELECT GET_LOCK('cmr_shipment_write',5);` should return `1`
   immediately from a `mysql` client, confirming nothing is mid-write.
3. `DROP TABLE shipment_create_attempts;`
4. Also remove its row from `schema_migrations`: `DELETE FROM schema_migrations WHERE version='023_shipment_create_attempts.sql';`
   — otherwise a future re-upgrade to 1.8.0 or later will skip re-creating the table, believing it was already applied.
5. Leave maintenance mode, then test login and one shipment.

This migration is purely additive (`CREATE TABLE IF NOT EXISTS`, no `ALTER` on any existing table), so dropping it
never risks data in `shipments`, `shipment_refs`, `pallets`, `customers`, or `history` — the foreign key it adds
(`shipment_create_attempts.sh → shipments.sh`) is `ON DELETE SET NULL` and lives entirely on the new table's side.

## 4. Database restore (last resort)

Use this only when data was damaged and the application rollback is not enough. Restores are manual.

The updater writes a gzip SQL dump before it applies migrations, and so does the backup action on the update-database page:

    storage/backups/cmr-before-migrations-YYYYMMDD-HHMMSS.sql.gz

1. Turn on maintenance mode. Stop PHP-FPM writes if possible.
2. Take a new dump of the current (damaged) database, so nothing is lost.
3. Create an empty database, or drop and recreate the tables you will restore. Do not restore on top of data you
   have not saved.
4. Restore:

       gunzip -c storage/backups/cmr-before-migrations-<stamp>.sql.gz | mysql -u <db-user> -p <db-name>

5. **Re-create the triggers.** The dump contains tables and rows only, not triggers. Run the two `history` trigger
   statements from `sql/schema.sql` (`history_no_update` and `history_no_delete`) so the append-only rule is back.
   Do not skip this step.
6. Restore the TOTP key that matches those secrets, if the 2FA secrets in the dump must work.
7. Run the update-database page. It should show the same version of migrations that the dump had recorded.
8. Leave maintenance mode, then test login and a shipment.

### Limits of a database restore

- Everything entered after the backup is lost, including shipments, customer changes, and history events.
- The history table is append-only by trigger (`history_no_update`, `history_no_delete`). The dump does not carry
  triggers, so they must be re-created (step 5). Without them, history could be edited after the restore.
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

# fnCtrl — backup and restore guide

How to protect an fnCtrl installation against data loss, how to check that backups work, and how to restore. The
whole procedure in this guide (key pair, encrypted backup, off-server decryption, tamper check, verification,
rehearsal restore, refusal cases) was executed on a scratch installation during the 2.11.1 product validation.
`ROLLBACK.md` § 4 keeps the short version for use during a failed update.

## 1. What must be protected

| Item | Where | How it is backed up |
|---|---|---|
| Database (shipments, customers, users, history, settings) | MariaDB | `bin/fncontrol-backup.php` (daily) and your hosting panel's database backup |
| Shipment files (loading photos, POD signatures and photos, documents) and logos | `storage/shipment-files/`, `storage/uploads/` | Files archive in the same fnCtrl backup set (on by default) |
| 2FA key | `storage/secrets/totp.key` | In the files archive **only when the set is encrypted**; also keep a separate offline copy |
| `config.php` | site folder | Your panel's file backup or an offline copy (it holds the database password) |
| Application files | site folder | Not needed: reinstall the same release ZIP |

Without the 2FA key, every user's two-step verification must be reset. Without the backup private key, encrypted
backups cannot be read. Keep both offline, each in two places.

## 2. Set up encrypted backups (once)

1. On an administrator's computer with PHP 8.3+ (never on the server), from a copy of the fnCtrl release:

        php bin/fncontrol-backup-key.php /secure/place/fnctrl-backup.key

   It writes the private key (mode 0600) and prints the public key.
2. Copy the private key to a second offline location (for example an encrypted USB key in a safe).
3. Paste the public key into General Settings › System › "Backup encryption key (public)" and save.
4. Set the retention (default 30 days; the newest backups are always kept) and keep "Include shipment files in
   scheduled backups" ticked.
5. Install the daily cron job as the site user (`INSTALL.md` § 7):

        40 2 * * * php /home/<site-user>/htdocs/<site>/bin/fncontrol-backup.php >/dev/null 2>&1

6. Run it once by hand and check the result:

        sudo -u <site-user> php bin/fncontrol-backup.php
        ls -l storage/backups/

   A set consists of `cmr-scheduled-<stamp>.sql.gz.fncb` (database), `.files.tar.gz.fncb` (files) and
   `.manifest.json` (hashes and row counts). Exit code 0 = OK, 2 = database saved but files archive failed.

The server can encrypt but never decrypt: a stolen server copy does not reveal the data.

## 3. Off-site copies

fnCtrl writes its backups on the same server. Copy them elsewhere every day, for example with `rsync` from a backup
host, and keep the hosting panel's own backups on. Copy `storage/secrets/totp.key` to a **different** destination
than the database dumps (see `SECURITY.md` § 3). Do not archive the whole `storage/` folder as one unencrypted
tarball.

## 4. Check a backup

On the computer with the private key:

    php bin/fncontrol-backup-decrypt.php /secure/place/fnctrl-backup.key cmr-scheduled-<stamp>.sql.gz.fncb
    php bin/fncontrol-backup-decrypt.php /secure/place/fnctrl-backup.key cmr-scheduled-<stamp>.files.tar.gz.fncb

A file that was changed or damaged is refused ("backup is damaged or was changed", exit 7). Then, with the manifest
next to the dump:

    php bin/fncontrol-restore.php cmr-scheduled-<stamp>.sql.gz --verify-only

It prints the format, tables, rows and triggers and `VERIFY OK`. This needs no database.

## 5. Rehearsal restore (monthly; production untouched)

Run on the server (or on a test server with the same release), into a **separate empty database**:

1. Copy the decrypted `.sql.gz`, `.files.tar.gz` and `.manifest.json` to the server, for example to `/tmp/restore/`.
2. Create an empty database and give the fnCtrl database user rights on it:

        CREATE DATABASE fnctrl_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
        GRANT ALL PRIVILEGES ON fnctrl_restore_test.* TO 'fncontrol'@'localhost';

3. Restore, with the files into an empty scratch folder:

        sudo -u <site-user> php bin/fncontrol-restore.php /tmp/restore/cmr-scheduled-<stamp>.sql.gz \
          --target-db fnctrl_restore_test --files /tmp/restore/cmr-scheduled-<stamp>.files.tar.gz \
          --files-dir /tmp/fnctrl-restore-files --cleanup --yes

   Expected: `RESTORE OK`, the number of files restored, and a JSON report in `storage/logs/`.
4. Compare a few row counts (shipments, pallets, customers, users) with the live database. The history of the live
   database has a few more rows (events after the backup, including the backup itself).
5. Drop the test database and delete the scratch folder and the decrypted files.

The tool refuses a target that is not empty (exit 3) and never drops or overwrites tables. With `--cleanup` a failed
restore removes only the tables it created, so it can be retried.

## 6. Real restore (disaster recovery)

Use this only when the live database is lost or damaged and an update rollback (`ROLLBACK.md`) is not enough.

1. Announce downtime. Put the site in maintenance mode: create `storage/updates/maintenance.flag` (as the site user).
2. Stop the cron jobs or let them skip (they exit 4 during maintenance).
3. Take a copy of the damaged database (`mysqldump`) for later analysis.
4. Create a new empty database, or empty the existing one (drop all tables) **after** step 3.
5. Restore the newest good backup into it, with the files:

        sudo -u <site-user> php bin/fncontrol-restore.php /tmp/restore/cmr-scheduled-<stamp>.sql.gz \
          --files /tmp/restore/cmr-scheduled-<stamp>.files.tar.gz --cleanup --yes

   Without `--target-db` the tool restores into the database in `config.php`, and only when maintenance mode is on.
   Add `--restore-secrets` only when the 2FA key was lost too; an existing different key is never replaced.
6. If you restored into a new database name, update `db.name` in `config.php`.
7. Remove `storage/updates/maintenance.flag`. Sign in, open System health and Integrity, and check the newest
   shipments. Everything done after the backup time is lost and must be entered again (check paper CMRs and the
   scan devices).
8. Make a fresh backup.

A database restore does not change application files. If the backup comes from an older fnCtrl release, see
`ROLLBACK.md` § 4 "Files after restoring an older backup".

## 7. Measured figures

| Item | Measured |
|---|---|
| Restore of a 200,000-row history (format 2) | 29.7 s (scratch server, 2.10.0 audit) |
| Rehearsal restore of a small installation (30 tables, 510 rows, 2 files) | RESTORE OK, row counts matching (2.11.1 validation; not timed) |

Plan your recovery-time objective with your own data volume: run the rehearsal and note how long it takes.

# fnCtrl — upgrade and rollback guide

The current, release-independent procedure to install an fnCtrl update and to go back if it fails. What each release
changes, and any extra step it needs, is in `UPGRADE.md` (one section per release) and `ROLLBACK.md` (one section per
release, plus database notes). Read the sections of every release between your version and the target version.

The signed-update path below (unsigned package refused, tampered package refused, signed package validated and
applied, integrity check, file rollback) was executed on a scratch installation during the 2.11.1 product validation
(2.11.0 → 2.11.1 with a test signing key).

## 1. How updates work

- An update package is a ZIP with a manifest that lists every changed or deleted file with its SHA-256 and the
  SHA-256 the file must have **before** the update (the base version). The manifest is signed by the supplier
  (Ed25519). The public key is built into fnCtrl; the private key never leaves the supplier.
- A package updates exactly one base version to one target version (for example `2.11.1 → 2.11.2`). The supplier may
  also provide a direct package from an older version. If your version is older still, install the packages in order.
- Before changing anything the updater checks the signature, the required PHP extensions, the file hashes of the
  package and of your installed files. It then turns maintenance mode on, makes a database backup, keeps a verified
  copy of every file it replaces, copies the new files, verifies them, runs the database migrations (if any) and
  writes a new integrity baseline.
- An update never changes `config.php`, `storage/` or your data, except through the migrations listed in
  `UPGRADE.md`.

`docs/RELEASE_COMPATIBILITY.md` lists, per release, the supported base versions and whether a migration runs.

## 2. Before you start

1. Read `UPGRADE.md` for every release up to the target. Note migrations and manual steps.
2. Choose a quiet time outside loading windows; tell users the system will be unavailable for about 15 minutes.
3. Make a database backup and copy it **off the server** (`FNCTRL_BACKUP_RESTORE_GUIDE.md`); the updater's own backup
   stays on the same server.
4. Keep an offline copy of `config.php` and `storage/secrets/totp.key` (treat as secrets).
5. Check General Settings › Integrity: all files should match. A file you changed locally will be reported by the
   updater and must be resolved first.
6. Write down the current version (page footer) and the SHA-256 of the package from the supplier's release notes.

## 3. Method A — signed update in the application (recommended)

1. Sign in as an administrator. Open General Settings › **Updates**.
2. Either:
   - **Online offer**: when the licence includes updates, the page shows "Your supplier offers fnCtrl X for this
     installation". Press **Download and check**. The download is compared with the offered checksum and checked
     like an upload; or
   - **Upload**: choose the signed ZIP from the supplier and upload it.
3. The page shows the validation result: signature, base version, files to change, migrations. A package that is not
   signed, was changed after signing, or does not match your installed version is refused, and nothing is changed.
4. Press **Apply update…**, enter your password and tick the confirmation. Wait for "Update applied successfully".
5. If the updater reports a migration error, maintenance mode stays on: do not leave it; follow `ROLLBACK.md` and
   contact the supplier with the report from `storage/updates/`.
6. Leave maintenance mode (if it is still on) and run the checks in § 5.

## 4. Method B — manual copy (only when Method A cannot run)

Use only a full release ZIP whose SHA-256 matches the published value. A manual copy skips the signature check and
the per-file backup.

1. Turn maintenance mode on (Updates page, or create `storage/updates/maintenance.flag`).
2. Keep the old tree: `cp -a <site> <site>-backup-<old-version>`.
3. Copy the release files over the tree: `app/ bin/ data/ docs/ lang/ public/ release/ sql/ tests/` and the root
   files. Do **not** copy `config.php` or anything under `storage/`. Delete files the release removed (listed in its
   `UPGRADE.md` section).
4. `cat VERSION` shows the new version; `php -l app/core/bootstrap.php` reports no syntax error.
5. Open General Settings › Database and run the pending migrations, if any.
6. Leave maintenance mode and run the checks in § 5.

## 5. After every upgrade

- [ ] The footer shows the new version; What's new lists it.
- [ ] General Settings › Database: no pending migration.
- [ ] General Settings › Integrity: all files match the new baseline.
- [ ] General Settings › System health: no new red line; cron jobs ran after the update.
- [ ] Sign in with a non-admin account; open New CMR, Shipments, Outbound; print one test CMR (or reprint an old one).
- [ ] If you use the API: one `GET /api/v1/ping` with a token returns 200.
- [ ] Make a fresh backup.

## 6. Rollback

Decide quickly: if the checks in § 5 fail and the cause is not obvious, roll back first and analyse afterwards.

| What failed | Action |
|---|---|
| Files only (no migration in the release) | **Revert last update…** on the Updates page (password + confirmation). It restores the replaced files and `VERSION` from the verified copies. "Database migrations were not reverted" is expected. |
| Manual copy (Method B) | Move the new tree aside and put `<site>-backup-<old-version>` back (`ROLLBACK.md` § 2). |
| A migration ran | Read the release's `ROLLBACK.md` section. Most migrations are additive and can stay under the older files; otherwise the database must be restored from the backup made before the update (`FNCTRL_BACKUP_RESTORE_GUIDE.md` § 6). |
| Data damaged | Database restore (`FNCTRL_BACKUP_RESTORE_GUIDE.md` § 6). Work done after the backup is lost. |

After a file rollback, Integrity reports "No integrity baseline found" until the next update; this is expected. If the
updater reports **Rollback incomplete**, do not run it again: keep maintenance mode on and contact the supplier with
the report in `storage/updates/`.

## 7. Release channel and signatures

- Update packages are signed by the supplier and checked by fnCtrl automatically. You do not need any key.
- Full release ZIPs (for new installations and Method B) are published with a SHA-256 checksum; compare it with
  `sha256sum` before use. They are not signed.
- Do not install packages from any other source. Do not edit files in the installation; local changes block updates.

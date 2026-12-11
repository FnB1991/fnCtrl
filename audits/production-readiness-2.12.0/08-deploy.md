# 08 — Data and deploy

Audited build `1382fd7` (2.12.0). Packages: `/mnt/project-files/releases/2.12.0/` (unsigned). Production NOT accessed;
which version production runs today is NOT VERIFIED (project notes say 2.11.1 or 2.11.2; both packages exist).

Evidence: `evidence/08-migrations.txt`, `evidence/08-migration-032-algorithm.txt`, `evidence/08-backup-restore.txt`,
`evidence/08-packages.txt`, `evidence/07-08-test-suite.txt`, `00-base.txt` (package equivalence).

## 8.1 Package integrity

| Check | Result | Status |
|---|---|---|
| `fnctrl-2.12.0-full.zip` vs `git archive 1382fd7` | byte-identical content, 0 diffs | VERIFIED (`00-base.txt`) |
| `SHA256SUMS.txt` | full, 2.11.1→2.12.0, 2.11.2→2.12.0 all OK | VERIFIED (`08-packages.txt`) |
| Migrations shipped in each update package | both carry exactly `032_scan_events_group_scope.sql` (manifest `migrations`) | VERIFIED (`08-packages.txt`) |
| Signature | packages are **unsigned**; the updater refuses unsigned packages (fixed key `U1`, `app/core/product.php`). Signing is Felipe's step. | VERIFIED (code) / pending owner |
| **DEP-01 INFO** | `CHANGELOG.md:5` says "Package: 2.11.3 → 2.12.0", but the delivered packages start from 2.11.1 / 2.11.2 (2.11.3 was never packaged separately). Release notes and the chosen package must match the production version. | VERIFIED |

## 8.2 Migrations — reversibility and locking

`evidence/08-migrations.txt`: 32 files (two `009_*`), **no down/rollback migration files and no down function** in
`app/core/migrations.php`. Some files carry a manual rollback comment (023, 024, 025, 027).

| Migration in this release | Statement | Reversible? | Locking |
|---|---|---|---|
| 032 (only one in both packages) | `ALTER TABLE scan_events MODIFY COLUMN sh_expected VARCHAR(1024) NULL` (`sql/migrations/032_scan_events_group_scope.sql:7`) | Not by script. Narrowing back is unsafe and `ROLLBACK.md:12-17` explicitly says leave the column wide; 2.11.x code works with it. Forward-only but harmless. | **Table rebuild**: on MariaDB 10.11 `ALGORITHM=INSTANT/NOCOPY/INPLACE` refused ("Cannot change column type"), `COPY` requires at least `LOCK=SHARED` (writes blocked). 200,000 rows: 0.873 s. VERIFIED (`08-migration-032-algorithm.txt`). |

**DEP-02 LOW**: 032 blocks writes to `scan_events` during the copy. It runs inside the updater's maintenance window
(no scanning possible anyway), so the impact is the duration only; production row count NOT VERIFIED (harness = 0 rows,
test = 200k rows < 1 s). Not a blocker.

Historical destructive statements (already applied in production long ago): `002:18 DELETE FROM shipment_refs WHERE active=0`,
`010:2 DROP INDEX uq_crn`, `029:26-27 DELETE … admin.label_test`. Not part of this deploy.

Migration runner: single named lock `fncontrol_migrations` (`app/core/migrations.php:43-54`); all pending files are read
and split before the first statement runs (`:31-36`). DDL auto-commits in MariaDB, so a failure inside a migration
leaves the DDL done so far; the updater then keeps maintenance on (see 8.3). Not fault-injected live for 032.

## 8.3 Backup before deploy, updater flow, rollback

Code (`app/core/system_updates.php:1124-1162`, `update_apply`):

1. base check before any lock or file change (`:1127`);
2. maintenance on (`:1132`, `update_maintenance_begin` `:477`);
3. **DB backup mandatory** (`:1133` → `update_backup_database` `:486-500` → `migration_backup()` `app/core/migrations.php:25-29`
   → `backup_create()` `app/core/backup.php:397`; every failure path throws `err_backup_db` / encryption unavailable /
   disk space, which aborts the update before any file is swapped);
4. verified per-file backup (`:1134`, SHA-256 of each copy `:506+`);
5. stage, swap, delete, write VERSION, **verify deployed files before migrations** (`:1135-1141`);
6. migrations (`:1142`);
7. failure before migrations → automatic file rollback (`update_rollback_files` `:1071`); failure after migrations started →
   **no file rollback, maintenance stays on** (`update_rollback_keep_maintenance` `:1008`), operator follows `ROLLBACK.md`.

Rollback procedure (`release/production/ROLLBACK.md:5-17`): 2.12.0 → previous is **files only** ("rollback latest files"
on the System update page); leave the database as it is (032 stays). If data is damaged: DB restore from the pre-update
backup, work done after it is lost (`FNCTRL_UPGRADE_AND_ROLLBACK_GUIDE.md:85-86`). The guide asks for an extra backup
copied off the server and announces ~15 minutes downtime (`:30-31`).

| Check | Result | Status |
|---|---|---|
| Backup before deploy | enforced by code (step 3) | VERIFIED (code) |
| Real backup on the harness | `bin/fncontrol-backup.php` → `.sql.gz` + `.files.tar.gz` + manifest, `--verify` → `VERIFY OK`, 0.136 s | VERIFIED (`08-backup-restore.txt`) |
| **Real restore** | `bin/fncontrol-restore.php <dump> --target-db fnrestore --yes` → `RESTORE OK (506 statements)`, 30 tables, 466 rows, 0.142 s. Per-table `COUNT(*)` + `CHECKSUM TABLE` live vs restored: 28/30 identical; the 2 differences are exactly the rows written *by the backup run itself* after the dump (`history` id 74 "Backup created", `settings.backup_scheduled_at`). Both append-only triggers present in the restored DB. | VERIFIED (`08-backup-restore.txt`) |
| Files archive restore (`--files`) | not executed (would overwrite the harness storage) | NOT VERIFIED |
| Encrypted backup (`.fncb`) restore with the offline private key | harness has no key pair; production uses encryption | NOT VERIFIED |
| Restore on production-size data | harness DB is tiny (17 KB dump) | NOT VERIFIED |
| Update apply + automatic file rollback with this package, and its duration | packages are unsigned and the harness has no private key; the harness already runs 2.12.0. A rehearsal of 2.11.0→2.11.2 + rollback was done on 2026-12-10 with a test key in another session (project note) — **not this release**. | NOT VERIFIED |
| Rollback duration | not measured | NOT VERIFIED |
| Upgrade/rollback test files in the suite | `tests/v161_update_rollback_test.php`, `tests/v260_rollback_integrity_baseline_test.php` pass in the 200/200 run | VERIFIED (`07-08-test-suite.txt`) |

## 8.4 Findings

| ID | Severity | Finding |
|---|---|---|
| DEP-03 | MEDIUM (process) | The upgrade path of the package that will actually be signed (2.11.1→2.12.0 or 2.11.2→2.12.0) and its file rollback were **not rehearsed** for this release; rollback duration unknown. |
| DEP-04 | MEDIUM (process) | Restore of an **encrypted** production-format backup (`.fncb`) with the offline key, and `--files` restore, never exercised in this audit. A backup that has not been restored is unproven. |
| DEP-02 | LOW | Migration 032 is a COPY rebuild with write lock on `scan_events` (inside maintenance). |
| DEP-05 | LOW | No down migrations; rollback = files only + full DB restore as last resort (loses work after backup). Documented. **Addendum 2026-12-10 23:25 UTC (closing run, see `11-veredito.md` R-04):** for the 2.12.0 update actually applied in production, the pre-migration backup is sealed with the lost key, so its rollback is files only and no readable fnCtrl DB point exists before the update → MEDIUM for that update. |
| DEP-01 | INFO | CHANGELOG package line (2.11.3→2.12.0) differs from delivered packages. |

Every "OK" above is challenged in `10-refutacao.md` (section 8).

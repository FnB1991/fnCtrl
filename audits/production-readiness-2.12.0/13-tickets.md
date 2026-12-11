# 13 — Tickets from the production-readiness audit of 2.12.0

Drafts in issue format (title, severity, scope, steps to reproduce, acceptance criteria), in the order Felipe set on
2026-12-10 23:49 UTC. **Filed on GitHub 2026-12-11 00:15 UTC** (Felipe: "pq n finalizar?"): T-01 #47, T-02 #48, T-04 #49, T-05 #50, T-06 #51, T-07 #52, T-08 #53, T-09 #54, T-10 #55, T-11 #56, T-12 #57, T-13 #58 (FnB1991/fnCtrl). T-03 is done and was not filed. Scope: *product* = change in FnB1991/fnCtrl;
*ops* = production host, no code change. Evidence references point into this audit folder.

---

## T-01 — R-04: Old encrypted backups are unreadable (lost private key)
- **Severity:** MEDIUM · **Scope:** ops (+ product doc)
- **Context:** the backup private key used before 2026-12-10 is on none of the three hosts; about 80 `.fncb` sets,
  incl. the 2.12.0 pre-migration backup `cmr-before-migrations-20261210-211159.sql.gz.fncb`, cannot be decrypted.
  Mitigated: host plaintext dumps 2026-12-03…10 exist (R-08 c); new key pair `wbNM…` in triple custody (K3).
- **Steps:** `php bin/fncontrol-backup-decrypt.php <any available key> storage/backups/<set dated before 2026-12-10>.sql.gz.fncb` → fails.
- **Acceptance:** (1) the unreadable sets are listed by name in an ops note and marked (kept or deleted by owner
  decision, recorded); (2) a restore of a set sealed with `wbNM…` is drilled from the off-site copy (VERIFY OK +
  `plain_sha256` equal); (3) `FNCTRL_BACKUP_RESTORE_GUIDE.md` states that losing the private key makes every backup
  sealed with it unrecoverable and requires two independent copies, read back by derivation.

## T-02 — R-02: `/root/.my.cnf` connects as the application user `cmrweb`
- **Severity:** LOW · **Scope:** ops
- **Steps:** `sudo mariadb -e 'SELECT CURRENT_USER()'` → `cmrweb@…`; `sudo mariadb <otherdb>` → misleading error 1049.
- **Acceptance:** root's client config either uses a dedicated admin/backup account (least privilege for dump:
  `SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT`) or is documented as intentional; the backup job (R-08 script uses
  `/root/.my.cnf`) still passes a run after the change.

## T-03 — R-06: Foreign root installer in the site tree — **DONE 2026-12-11**
- **Severity:** LOW · **Scope:** ops
- **Done:** moved to `/opt/fnctrl-tools/`, `root:root` 500, sha256 `c4df69cf…4862`, copy in evidence. Integrity screen
  shows it Missing until the next update rewrites the baseline (expected).
- **Remaining acceptance:** after the next update, the integrity screen shows 0 differences.

## T-04 — R-05: HSTS without `includeSubDomains`
- **Severity:** LOW · **Scope:** ops (domain-wide decision) + product doc
- **Steps:** `curl -sI https://cmr.fnsolutions.online/ | grep -i strict` → `max-age=31536000` only.
- **Acceptance:** owner decision recorded. If enabled: every `*.fnsolutions.online` host serves valid HTTPS first, then
  `includeSubDomains` is added (preload only after weeks without issues). The shipped nginx example states the trade-off.

## T-05 — R-01: Restore CLI reports `Files restored: 0` without saying why
- **Severity:** LOW · **Scope:** product
- **Steps:** run `bin/fncontrol-restore.php <set> --files --target-db <empty>` into a files dir that already holds
  identical files → report `"restored": 0` (`app/core/restore.php:481-485` skips identical files silently).
- **Acceptance:** the report and CLI output count `restored`, `skipped_identical` and `refused_different` separately;
  a test covers all three; JSON report format documented.

## T-06 — R-03: `storage/logs/` is empty in normal operation
- **Severity:** INFO · **Scope:** product doc
- **Acceptance:** `FNCTRL_ADMINISTRATOR_GUIDE.md` says where application errors go (PHP-FPM error log of the site) and
  that `storage/logs/` holds only restore reports.

## T-07 — R-07: Backup key leaves the PC only on installer USB media
- **Severity:** LOW · **Scope:** ops
- **Acceptance:** one copy on dedicated offline media kept apart from the PC (or paper in a safe), read back by
  derivation (`wbNM…`); password manager recovery codes saved; custody table in `11-veredito.md` updated.

## T-08 — R-08 residual: plaintext backups already in OneDrive
- **Severity:** HIGH until resolved (fixed for new backups 2026-12-10 23:58 UTC) · **Scope:** ops
- **Steps:** `sudo rclone lsl onedrive:fnControl-backups` → `db-*.sql.gz`, `files-*.tar.gz` (plain, incl. 2FA key).
- **Acceptance:** (1) the first unattended 02:00 run of the new script logs `OK` and adds an encrypted set to
  `onedrive:fnControl-backups-encrypted`; (2) restore of an off-site encrypted set drilled on the PC (VERIFY OK, hash =
  `plain_sha256`); (3) then the plaintext folder is deleted (owner decision recorded with date) or kept with a reason;
  (4) `/root/fncontrol-backup.bak-20261211` deleted once (1)–(3) are done; (5) consider rotating the TOTP key and DB
  password if the folder was ever shared.

## T-09 — A-01: A non-admin user manager effectively holds every non-admin permission
- **Severity:** MEDIUM (design, owner decision) · **Scope:** product
- **Steps (`03-autz.md` A-01):** as a non-admin user with `admin.users`: grant `reports.export` to another user; reset a
  user's password → the temporary password is returned in clear; create a user with a chosen password.
- **Acceptance (if the owner wants a change):** either granting a permission requires holding it, or `admin.users` is
  admin-only; temporary passwords go to the user (e-mail/reset link), not to the manager; the Users page warns what
  `admin.users` implies. Tests for each refusal.

## T-10 — INP-01: Loading photos accepted for a shipment that does not exist
- **Severity:** MEDIUM · **Scope:** product
- **Steps (`05-entrada.md` INP-01):** as a user with `loading.confirm`, POST loading photos with `sh=''` or a future SH
  (e.g. `NL2612-0099`) → files and History rows are stored.
- **Acceptance:** `add_loading_photos` refuses unknown or cancelled SH (same check as `pod_record()`), nothing is
  written; existing orphan rows can be listed and removed by the sweep; regression test for empty, unknown, cancelled SH.

## T-11 — EXP-02: Application code writable by the PHP-FPM user
- **Severity:** MEDIUM · **Scope:** product (self-update design) + ops
- **Steps:** `find app public bin -writable` as the site user → files listed.
- **Acceptance:** design decision recorded: either an update mode where code is read-only for PHP-FPM and the updater
  runs as a separate user/CLI, or documented acceptance of the risk with the integrity baseline kept outside the
  PHP-writable tree.

## T-12 — LOG-04: Passwords typed into the login field are stored and shown
- **Severity:** LOW · **Scope:** product
- **Steps:** failed login with a password typed into the login field → stored in `login_attempts.login` 30 days
  (`app/core/auth.php:344`) and shown on the Users page for 15 minutes (`app/views/users.php:16`).
- **Acceptance:** failed logins for non-existent accounts store a hash or a masked value; the Users page never shows the
  raw string; test covers it.

## T-13 — LOW / INFO batch
| ID | Item | Acceptance |
|---|---|---|
| SES-01 | Admin sessions exempt from "log everyone out" (`app/core/auth.php:144,154`) | Separate "log out admins too" action, or documented. |
| ERR-01 | API says "needs database update 030" when the DB is down (`app/core/api.php:287-289`) | DB unreachable → 503 `database_unavailable`. Test. |
| ERR-02 | Undefined key `reason` (`app/actions/shipments.php:43`) | No warning; test with the field missing. |
| LOG-02 | Full exception logged in TOTP paths (`app/views/password.php:26`, `public/login.php:84`) | Log message + class only. |
| LOG-03 | POD tokens in nginx access log | nginx example masks the query string for POD routes, or tokens move to POST/path with short life. |
| TX-01 | File writes outside the DB transaction | Documented; sweep covers it (verify). |
| DEP-02 | Migration 032 COPY rebuild locks `scan_events` | Note in UPGRADE: runs inside maintenance, ~1 s per 200k rows. |
| DEP-03/04 | Package rehearsal and encrypted restore not exercised before deploy | Release checklist: staging rehearsal + `.fncb` restore drill are required steps. |
| DEP-01 | CHANGELOG package line says 2.11.3→2.12.0 | Correct the line. |
| EXP-01/03 | nginx version; group-writable files | `server_tokens off` in the example; archive modes 644/755. |
| DEPS-01..03 | PHP 8.3 EOL 2027-12-31; PHP QR Code 1.1.4 and jsQR 1.4.0 unmaintained | Track; CVE lookup when OSV is reachable. |
| C4 note | Prod CLI is PHP 8.4.28; site FPM version unknown | Read FPM version from System health; align notes and CI. |

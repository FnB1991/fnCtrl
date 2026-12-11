# 11 — Verdict (REVISED 2026-12-10 ~22:55 UTC, item 3 closed 23:13 UTC, verdict qualified 23:25 UTC, K1+K2 met 23:30 UTC, K3 met 23:49 UTC)

> Source of the revision: Felipe's message of 2026-12-10 22:53 UTC (closing run of `12-condicoes.md`, executed by
> Felipe in paste mode). **Update 23:30 UTC:** the raw outputs behind items 1, 2 and 4 are now in `evidence/`
> (`12-c1h.txt`, `12-c4.txt`, `12-c2-restore-db.json`, `12-c2-restore-files.json`, `12-c2-manifest.json`), each rebuilt from
> Felipe's paste and matching the sha256 computed on the server (`evidence/12-ev-server-hashes.txt`). They were executed by
> the operator, not by the auditor (no SSH), but they are now on file and checked. Only the C2 decrypt step (`VERIFY OK`,
> `plain_sha256`) and the per-file hash check of the files archive remain **transcribed from the 2026-12-10 session, not captured to file**.
> The original verdict is kept unchanged at the end of this file.

## State

Production was **already on 2.12.0**, updated at **20:12 UTC on 2026-12-10, before the original verdict** (which assumed
2.11.1/2.11.2 and a future deploy). The four blockers therefore became a **retroactive verification of the installed
system**, not deploy gates. Nothing in this audit changed production code; the only production writes were Felipe's
(new backup key pair, one backup, a scratch drill database).

## VERDICT: **GO** — four blockers PASS (K1–K3 met); R-08 (plaintext off-site backup) fixed for new backups 2026-12-10 23:58 UTC, residual exposure = existing plaintext copies in OneDrive (owner decision)

Per the rule of `12-condicoes.md` the four blockers decide GO/NO GO, and all four PASS. R-08 (found 23:54 UTC, HIGH) was
not a defect of the audited build but of the host's own backup job. On Felipe's decision ("Corrigir agora") the host script
was replaced at 23:58 UTC; see R-08 below. What remains of R-08 is the plaintext sets already in `onedrive:fnControl-backups`
(two ISO weeks), which are also the only off-site readable pre-2.12.0 database point: keep or delete is the owner's call.

Build identity (item 3) is observed by the auditor (3a + 3b). Items 1, 2 and 4: raw outputs on file since 23:30 UTC
(K1, K2). K3 (custody of the new backup private key) recorded and verified by derivation at 23:49 UTC.

**Closure conditions (all required; any one missing by 2026-12-11 → the affected item reverts as stated):**

| # | Condition | Files / record | If not met |
|---|---|---|---|
| K1 | **MET 23:19 UTC.** Raw outputs of C1-H and C4 re-run to file, with `date -u` and `hostname` | `evidence/12-c1h.txt`, `evidence/12-c4.txt` | items 1 / 4 stay "reported" → verdict stays PROVISIONAL |
| K2 | **MET 23:19 UTC.** The two restore JSON reports and the drilled backup's manifest copied from the server | `evidence/12-c2-restore-db.json`, `evidence/12-c2-restore-files.json`, `evidence/12-c2-manifest.json` | item 2 stays "reported" |
| K3 | **MET 23:49 UTC (3/3 copies derive `wbNM…`; custody recorded below).** Custody of the **new** backup private key (public `wbNM…`) recorded: primary location, **second copy** location, date stored, and a fingerprint check of both copies (sha256 of the key file, never the key itself) | section "Backup key custody" below | **item 2 reverts to FAIL** (C0.2 already failed once for exactly this reason) |

| # | Blocker | Status | Basis (reported) |
|---|---|---|---|
| 1 | Docroot | **PASS** | Root `public/`. 12 sensitive paths → 404, each with cache-buster and `cf-cache-status: DYNAMIC` (never HIT); no `X-Powered-By`; root `/` → 302 (relative) with HSTS max-age 1 year. |
| 2 | Restore | **PASS after a C0.2 FAIL** | The backup private key was on none of the three hosts → the ~80 existing `.fncb` backups are unreadable. New pair generated with `bin/fncontrol-backup-key.php`, public key `wbNM…` stored in settings; backup `cmr-scheduled-20261210-233936`; drill: manifest consistent, both files decrypted, `VERIFY OK`, `plain_sha256` equal, restore 3,569 statements, 30/30 tables count = manifest, triggers `history_no_update`/`history_no_delete` present, files archive 3/3 hashes equal. |
| 3 | Version and signature | **PASS** (3a: 216/216 audited files identical, one foreign file R-06; 3b: signed package validated, manifest = audited 2.11.2→2.12.0 package) | Version 2.12.0; `032_scan_events_group_scope.sql` applied 20:12:00 with checksum `c6f5af36…2528` = the file at 1382fd7; `scan_events.sh_expected` = `varchar(1024)`; tree OK against `CHECKSUMS-2.12.0.sha256` (0 FAILED); rollback set `2.12.0-20261210-211159-5fbaad44` complete. **Open:** (3a) is the production baseline equal to 1382fd7? (3b) was the applied package signed? |
| 4 | Production config | **PASS** | No `app.debug`, no `admin_2fa_fail_open`; `display_errors` and `display_startup_errors` Off in CLI and every FPM pool; `expose_php` Off; `zend.exception_ignore_args` On; **MariaDB 11.8.10** (= CI); `totp.key` 600, readable by the site user; disk 81 % free; maintenance off. |

### What the K1/K2 files show (auditor's reading)

- **C1-H** (`12-c1h.txt`, 23:19:00 UTC, host `cloudpanel`): `/` → `HTTP/2 302`; the 11 sensitive paths → `HTTP/2 404`;
  every response `cf-cache-status: DYNAMIC`; `server: cloudflare`; no `x-powered-by`; HSTS `max-age=31536000`;
  `x-content-type-options: nosniff`; CSP with per-request nonce on app-rendered responses. **Item 1 PASS.**
- **C4** (`12-c4.txt`, 23:19:02 UTC): the `config.php` grep for `debug|fail_open|display_errors` printed **no line** (keys
  absent); CLI `display_errors`/`display_startup_errors`/`expose_php` Off, `zend.exception_ignore_args` On; every installed
  FPM `php.ini` (7.1–8.5) has the three directives Off; **no pool file overrides them** (empty grep of `pool.d/`); MariaDB
  **11.8.10**; `totp.key` 0600 owner site user, readable by it. **Item 4 PASS.** Note: the CLI is **PHP 8.4.28**; project
  notes said production runs 8.5. Which FPM version serves the site is not in this output; it does not change the PASS
  (all versions Off, no override), but the runtime version should be read from System health or the vhost (INFO).
- **C2** (`12-c2-*.json`): manifest `format 2`, app 2.12.0, `last_migration 032_…`, database **and** files archive
  `"encrypted": true`, 30 tables / 3,529 rows, triggers `history_no_delete`, `history_no_update`, 3 file entries, no
  `missing`/`hash_mismatch`. Both restore reports `ok: true`, `errors: []`, 3,569 statements, 30 tables created,
  `pending_migrations 0`, `triggers_recreated 0` (= the dump carried its own triggers, `app/core/restore.php:318-322`).
  `ok: true` means `restore_validate()` ran `SELECT COUNT(*)` on every table of the restored DB and found it equal to the
  dump (`restore.php:192-199, 330-334`); the dump counts equal the manifest counts (all 30 tables compared). **Item 2 PASS
  (provisional on K3).** The files report shows `"restored": 0` into `/tmp/drill/files`: the R-01 reporting gap; the 3/3
  file hashes come from the transcribed session, not from this report.

### Backup key custody (K3 — to be filled by Felipe; no key material in this file)

C0.2 was a FAIL: the previous private key existed on none of the three hosts, and about 80 backups became unreadable
(R-04). Item 2 rests entirely on the new pair, so the custody of its private key is part of the PASS.

Record (Felipe, 2026-12-10 23:39 UTC = 2026-12-11 00:39 CET). Criterion per copy: the public key **derived from that copy**
equals `wbNM…` (a copy that was not read back is not a copy). All three copies meet it.

The backup private key is held in **three verified copies: two on the same Windows machine (key file and a local password
manager with 2FA) and one on removable media; no cloud copy; the server does not store it** (Felipe, 23:49 UTC). Only two
copies are independent of each other (the machine and the USB drive).

| Copy | Location / medium | Date | sha256 of key file | Public key derived | Status |
|---|---|---|---|---|---|
| 1 | Windows PC, user profile file `fnctrl-backup.key` | 2026-12-11 | `9e133d227e1eed3b42aae2b82219cdec73ba614712d4b3d9346f9f453fce3cff` | `wbNM…` | verified |
| 2 | Password manager on the same machine, **no cloud sync**; 2FA on: TOTP in an authenticator app on the owner's phone, **no recovery codes** | 2026-12-11 | n/a (text entry) | `wbNM…` | verified by read-back |
| 3 | USB drive labelled `RUFUS_BOOT` (E:) | 2026-12-11 | `9e133d22…` (= copy 1) | `wbNM…` | verified, ejected |

Notes:
- **Hash discrepancy to explain:** at 23:28 UTC copy 1 was reported as sha256 `d131bc34…99ea`; at 23:39 UTC as `9e133d22…3cff`.
  Both reports derive `wbNM…`, so the key material is the same; the file bytes differ (likely line endings or a re-save).
  The value as it stands now is `9e133d22…3cff` (copies 1 and 3 equal, reported 23:39 UTC); the earlier value is unexplained.
- No cloud copy (Felipe, 23:49 UTC): copy 1 is not in a synced folder.
- Copy 3 is on an installer USB drive (`RUFUS_BOOT`): rewriting that drive with a new installer image destroys copy 3.
  Re-verify copy 3 (or move it to dedicated media) before the drive is reused.

K3 criterion (derivation from every copy) is **met**.

**R-07 LOW (new, custody):** the key leaves the machine only on the USB drive, which is installer media. Loss of the machine
plus a rewrite of the drive = loss of the key again (C0.2 repeated). Copy 2 also depends on the phone: TOTP without
recovery codes means losing the phone locks copy 2. Recommendation: one copy on dedicated offline media kept apart from
the PC (or paper in a safe), and save the password manager's recovery codes.

Item 2 is **PASS**. If any copy later fails read-back and fewer than two remain, item 2 reverts to **FAIL**.

### Closing item 3 (what the auditor contributes)

**3a — baseline vs 1382fd7.** `update_integrity_baseline()` (`app/core/system_updates.php:337-376`) writes
`sha256  path` for every regular file under `app/ public/ lang/ bin/` (symlinks skipped, `app/Lib/QR/cache/` ignored,
`:325-329`), sorted with PHP `sort(SORT_STRING)`, joined with `\n` plus a final `\n`. The same algorithm run on
`git archive 1382fd7` gives **216 lines, file sha256 `d82d753deb21c89d765274fb34e542dd1aacf1440cf964d71f719578869e91db`**
(`evidence/12-expected-CHECKSUMS-2.12.0-from-1382fd7.sha256`). PASS predicate: the production file has the same sha256;
otherwise `diff` names the files that differ.

```bash
SITE=/home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online; date -u
sudo -u fnsolutions-cmr sha256sum $SITE/storage/updates/CHECKSUMS-2.12.0.sha256 $SITE/storage/updates/CHECKSUMS.sha256
sudo -u fnsolutions-cmr wc -l $SITE/storage/updates/CHECKSUMS-2.12.0.sha256
# only if the hash differs: copy the expected file to /tmp/expected.sha256 and
# diff <(sudo -u fnsolutions-cmr cat $SITE/storage/updates/CHECKSUMS-2.12.0.sha256) /tmp/expected.sha256
```

**3a — RESULT (2026-12-10 23:09 UTC, `evidence/12-c3a-baseline-comparison.txt`).** Production `CHECKSUMS-2.12.0.sha256`
(run 23:08:30 UTC on host `cloudpanel`): 217 lines, sha256 `37fb1c05…f342`. The expected list from 1382fd7 has 216 lines.
The pasted production list contains exactly one path absent from 1382fd7: `bin/fncontrol-installer.php`
(sha256 `c4df69cf…4862`). Adding that single line to the expected list and re-serialising with the updater's algorithm
gives **exactly `37fb1c05…f342`** → the other 216 entries (path and hash) are byte-identical to the audited commit.
**3a: PASS for every audited file; one file in production is not from the audited code (R-06).**

**3b — RESULT (2026-12-10 23:12 UTC, `evidence/12-c3b-signature-and-manifest.txt`).** `history/updates.json`:
`applied` 2.11.2→2.12.0 at 21:12:00+01:00 (= 20:12 UTC), `update_id 20261210-211159-5fbaad44`, migrations `032_…`,
immediately preceded by `started` "Package validated" at 21:11:59+01:00. Canonical hash of the applied manifest:
`requires=2.11.2 48f10c1e…3462` = the audited `fnctrl-update-2.11.2-to-2.12.0` manifest. **3b: PASS.**
Side effect found: the update's own pre-migration DB backup `cmr-before-migrations-20261210-211159.sql.gz.fncb` is sealed
with the lost key (R-04): the rollback-to-2.11.2 database point of this update is unreadable.

**3b — was the package signed?** Code chain (1382fd7): the System › Updates action calls `update_validate()`
(`app/actions/system-update.php:67`) → `update_manifest()` → `update_verify_signature($raw, manifest.sig)`
(`app/core/system_updates.php:149`, refusal paths `:106-124`, key list = fixed `U1`, `:66-67`); only after that it writes
the update-history entry `started … "Package validated"` (`system-update.php:69`) and runs `update_apply()`.

Where the evidence does **and does not** survive (corrections to the 22:57 UTC plan, read from the code):
- `storage/updates/staging/<id>/` holds only the files listed in `manifest.files` (`update_stage_files`, `:563-588`):
  **no `manifest.json` and no `manifest.sig` are ever written there**, so their absence proves nothing.
- The uploaded ZIP (the only place with `manifest.sig`) is deleted right after a successful apply
  (`update_remove_incoming`, `system-update.php:71`).
- `storage/updates/backup/<id>/manifest.json` is the manifest **of the package being applied** (2.12.0), re-encoded:
  `update_backup_database()` writes `json_encode($m)` where `$m` is the incoming package manifest (`:486-500`, called from
  `update_apply($zipPath, $m)`). It is not the old tree's manifest, so its `from`/`requires` names the package that went in.
- `storage/updates/history/updates.json` (`:301-304`) keeps `started` ("Package validated") and `applied` entries with the
  update id.

Machine evidence that closes 3b without a screenshot: (i) `history/updates.json` has `started` "Package validated" and
`applied` for `2.12.0-20261210-211159-5fbaad44` (an unsigned ZIP cannot reach `started`); (ii) the backup-set manifest
content equals the unsigned package of the same base (the signature covers exactly that manifest).

```bash
SITE=/home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online; date -u
sudo -u fnsolutions-cmr ls -la $SITE/storage/updates/ $SITE/storage/updates/backup/ $SITE/storage/updates/staging/
sudo -u fnsolutions-cmr python3 -c 'import json; [print(e) for e in json.load(open("'$SITE'/storage/updates/history/updates.json"))[:8]]'
B=$SITE/storage/updates/backup/2.12.0-20261210-211159-5fbaad44
sudo -u fnsolutions-cmr ls -la $B | head -12
sudo -u fnsolutions-cmr cat $B/manifest.json > ~/ev/c3b-applied-manifest.json
python3 -c 'import json,sys,zipfile; a=json.load(open(sys.argv[1])); b=json.loads(zipfile.ZipFile(sys.argv[2]).read("manifest.json")); print("requires/from:",a.get("requires"),a.get("from"),"| version:",a.get("version")); print("manifest content identical" if a==b else "DIFFERENT keys: "+", ".join(sorted(k for k in set(a)|set(b) if a.get(k)!=b.get(k))))' ~/ev/c3b-applied-manifest.json <path>/fnctrl-update-<base>-to-2.12.0.unsigned.zip
```

PASS for item 3 = 3a (hash equal, or a `diff` of the two lists with no differing entry — a different file hash alone is not divergence, adjustment of 22:57 UTC) **and** 3b (history `started`+`applied` for the id, manifest content identical).

## Evidence capture (plan agreed 2026-12-10 22:57 UTC)

| Item | Form | Files expected in `evidence/` |
|---|---|---|
| C1-H | re-run to file (capture) | `12-c1h.txt` |
| C4 | re-run to file (capture) | `12-c4.txt` |
| C2 restore | machine reports already on the server | `12-c2-restore-db.json` (`restore-20261210-224836-c9d96f.json`), `12-c2-restore-files.json` (`restore-20261210-225012-602a01.json`), `12-c2-manifest.json` |
| C2 decrypt hashes, counts, files hashes | transcription | labelled **"transcribed from the 2026-12-10 session, not captured to file"** |
| C3a / C3b | capture | `12-c3a.txt`, `12-c3b-*.txt/json` |

## New findings (from the closing run) — auditor's assessment

| ID | Reported | Auditor assessment (code-checked) | Severity |
|---|---|---|---|
| R-06 | (found by the auditor in the C3a comparison) | `bin/fncontrol-installer.php` is in production but in **no commit of FnB1991/fnCtrl** (0 commits on all 43 branches) and not in FnB1991/fnCtrl_Installer `main`. Identified 2026-12-10 23:10 UTC (Felipe's paste): 12,974 bytes, mode 0640, owner `fnsolutions-cmr`, created/modified **2026-11-25 23:53 CET** (before the git history recovery), header "unattended installer / repair tool for fnControl … Run as root (needed for clpctl, chown, and switching to the site user)"; uses `proc_open`/`passthru`/`shell_exec` with `escapeshellarg` (lines 37, 181, 189); no network, `eval` or `base64_decode` hits. Not web-reachable. `find $SITE -newer VERSION -type f` (outside storage) returned nothing → no code file changed after the 20:12 update. Assessment: a legacy operations tool, not part of the product and not malicious on the evidence seen; the risk is **privilege escalation**: a root-run script stored in a tree that the site user / PHP-FPM can write (EXP-02) — anyone who can modify it before an admin runs it as root gets root. No scheduled execution: `grep -rn fncontrol-installer /etc/cron* /var/spool/cron` and the site user's crontab (`grep installer`) returned nothing (2026-12-10 23:11 UTC). Recommendation (production change, Felipe's decision): first preserve it as evidence (sha256 `c4df69cf…4862` + a copy in `evidence/12-r06-fncontrol-installer.php.txt`, outside any web root), then move it to a root-owned location outside the site tree (`/root/fncontrol-tools/`, mode 0700/0600). If it is deleted instead, record that its **only** source was the production tree (no commit in any repository). | **LOW** (downgraded from MEDIUM: origin and content identified). **CLOSED 2026-12-11:** moved to `/opt/fnctrl-tools/`, `root:root` 500, hash unchanged. |
| R-08 | (found 2026-12-10 23:54 UTC, Felipe's paste) | **The automatic nightly backup is not fnCtrl's.** No crontab runs `bin/fncontrol-backup.php` (site-user crontab: housekeeping, verify-customers, licence-check only); `storage/backups/` holds a single `scheduled` set (the 23:39 drill, run by hand). The nightly job is `/etc/cron.d/fncontrol-backup` (root, 02:00, file dated 2026-11-17) → `/usr/local/bin/fncontrol-backup` (root 0700, 1,066 bytes, 2026-11-26, sha256 `56d041cf…ca2d`, in no repository): `mariadb-dump` of DB `cmrweb` via `/root/.my.cnf` → **plain** `db-<ts>.sql.gz`; `tar` of `config.php` + `storage/` (incl. `storage/secrets/totp.key`, DB credentials and `app_secret`) → **plain** `files-<ts>.tar.gz`; both kept 7 days in `/root/fncontrol-backups/daily` and copied with `rclone` to `onedrive:fnControl-backups` (ISO-week retention by `/usr/local/bin/fn-retention.sh`, also outside any repo); healthchecks.io ping (URL redacted here). Log: daily OK 2026-12-05 … 2026-12-10 02:00 CET. Consequences: (a) **confirmed 23:55 UTC: `rclone listremotes --long` → `onedrive: onedrive` (only remote, no `crypt`)**, so a full plaintext copy of all customer data, the 2FA key and the DB password sits in a third-party cloud — remote holds `db-`/`files-` 20261208, 20261209, 20261210 (and more within the two ISO weeks kept); (b) the new key pair `wbNM…` does not protect this backup at all; tonight's 02:00 run will again be plain; (c) **positive for R-04/DEP-05:** `db-20261210-0200.sql.gz` (198,907 bytes) exists locally and in OneDrive: written 01:00 UTC, before the 20:12 UTC update, so a **plaintext, readable database point before 2.12.0 exists** (restore not drilled). Local dir holds 8 dumps 2026-12-03 … 2026-12-10. `fn-retention.sh` sha256 `e7706bca…b438`. | **HIGH** (confirmed: plain OneDrive remote). **FIXED for new backups 2026-12-10 23:58 UTC:** `/usr/local/bin/fncontrol-backup` replaced (old kept as `/root/fncontrol-backup.bak-20261211`); new script `r08-fix/fncontrol-backup.sh` (sha256 `b559e3d1…f971` as written; installed with the healthcheck URL filled = `39149945db87a1c6abe0aa0c5bd32029bd8a22a2513136a71b1aae95a82d3441`, reproduced byte for byte by the auditor). It runs `bin/fncontrol-backup.php` as the site user (encrypted to `wbNM…`), uploads only if the name ends `.fncb` and the manifest says every part `encrypted: true`, to `onedrive:fnControl-backups-encrypted`, `rclone check`, 15-day remote retention; local plaintext dump/tar stays on the host (root, 7 days), never uploaded. Test run 23:58:19–23:58:32 UTC: `cmr-scheduled-20261211-005819.sql.gz.fncb` exit 0, rclone check 0 differences / 3 matching files, remote lists `.sql.gz.fncb` 212,972 B, `.files.tar.gz.fncb` 929,223 B, `.manifest.json` 2,573 B; log `OK`. **Incident 2026-12-11 00:00–00:02 UTC:** the rollback line of the install instructions was executed with the paste (shell history 1768 `cp -p …bak-20261211 …`), restoring the old script; one cron-environment test run at 00:01:25 UTC therefore ran the OLD script and uploaded one more plaintext pair (`db-/files-20261211-0101`). Reinstalled 00:02:48 UTC (sha `39149945…3441` confirmed); run under the cron environment (`env -i`, PATH=/usr/bin:/bin, as root via sh -c, appending to the cron log) at 00:02:48 UTC: exit 0, `cmr-scheduled-20261211-010248` encrypted, rclone check 0 differences / 3 files, log `OK`. **Off-site restore drill PASS 00:12 UTC** (`cmr-scheduled-20261211-010248` from OneDrive, decrypted on the PC, `VERIFY OK`, sha256 = `plain_sha256` `4c7911c1…786a`). **Residual (owner decision):** plaintext sets already in `onedrive:fnControl-backups` (incl. the 20261211-0101 pair) are no longer written or pruned. Ops inventory: `/usr/local/bin/fncontrol-update` (root; tars the site code without storage to `/root/fncontrol-backups/site-<ts>.tgz`; does not touch the backup script) and `/usr/local/bin/fncontrol-backup.bak-20261126` also exist outside any repo (INFO). |
| R-04 | Backups before 2026-12-11 sealed with a lost key — unrecoverable. Keep, marked. | Confirmed consequence of C0.2. Until the first good scheduled backup, the **only** readable restore point is `cmr-scheduled-20261210-233936` plus the CloudPanel backups. Includes the update's own pre-migration backup `cmr-before-migrations-20261210-211159.sql.gz.fncb`. **Mitigated by R-08 (c):** the host job's plaintext dumps (`/root/fncontrol-backups/daily`, 2026-12-03 … 2026-12-10, and OneDrive) are readable, incl. one before the update. | **MEDIUM** (raised from LOW: recovery capability, not cosmetics) |
| DEP-05 (worsened, then mitigated) | — | **Mitigated 23:55 UTC:** the host job's `db-20261210-0200.sql.gz` (01:00 UTC) is a readable pre-update point (R-08 c, not drilled). Original text: consequence of R-04 for the 2.12.0 update: its pre-migration DB backup is unreadable, so **rollback of 2.12.0 is files only**. There is **no readable database point before the update** (20:12 UTC); the oldest readable fnCtrl backup is `cmr-scheduled-20261210-233936` (after the update, after migration 032). If 2.12.0 damaged data, the only possible pre-update DB source is a CloudPanel backup taken before 20:12 UTC (not verified by this audit). Migration 032 itself only widens `scan_events.sh_expected` (`VARCHAR(32)`→`(1024)`), so a files-only rollback to 2.11.2 keeps a compatible schema. | **MEDIUM** for this update (DEP-05 was LOW in general) |
| R-01 | `fncontrol-restore.php` prints `Files restored: 0` over a target with pre-existing files, without a reason. | By design an **identical** file is skipped silently (`app/core/restore.php:481-483`) and a **different** existing file stops the restore with "a different file already exists, not overwritten" (`:485`). So nothing is silently lost; the defect is that skipped files are not counted or reported. | LOW (reporting) |
| R-02 | `/root/.my.cnf` connects as `cmrweb`; `sudo mariadb` is not root and fails with a misleading 1049. | Host configuration, not fnCtrl. It also means the C2/C3.6 commands that used `sudo mariadb` ran as `cmrweb` — record which account created and dropped the drill DB. | LOW (ops) |
| R-03 | `storage/logs/` has no application log, even after an update. | By design: `storage/logs/` is written only by the restore CLI (`bin/fncontrol-restore.php:100`); application errors go to the PHP/FPM error log (`07-erro.md` §7.2). | INFO (not a defect) |
| R-05 | HSTS without `includeSubDomains`/`preload`. | Matches the shipped nginx example (`max-age=31536000` only). Other subdomains (fnadmin, portainer, …) are separate apps; adding `includeSubDomains` is a domain-wide decision. | LOW |

Still valid from the original report: A-01, INP-01, EXP-02 (MEDIUM), LOG-04 and the other LOW/INFO items.

## Cron backup with the new key (open check, code basis)

The scheduled backup uses the same code path as the manual one: `backup_create()` reads the key through
`backup_public_key()` → `setting('backup_public_key')` (`app/core/backup.php:405`, `app/core/backup_crypto.php:39-46`),
and refuses to write a plaintext backup when a key is configured but sodium is unavailable (`err_backup_encryption_unavailable`).
So the cron should encrypt with `wbNM…`. To close it, after tonight's run:

```bash
sudo -u fnsolutions-cmr ls -lt --time-style=full-iso $SITE/storage/backups/ | head -4
sudo -u fnsolutions-cmr grep -E '"encrypted"' $SITE/storage/backups/<tonight's set>.manifest.json   # every occurrence must be true
```

## Not covered (revised)

1. (closed 23:13 UTC) Build identity: proven by 3a + 3b.
2. Production under load; a restore **into** the production database (only the scratch drill was done).
3. Tonight's scheduled backup with the new key (`encrypted: true`).
4. Everything in the original "NOT covered" list that was not part of the closing run (licence gates, Cloudflare client-IP handling, revoked-token test, fuzzing, DAST, fnAdmin itself, legal pack).
5. The C3 staging rehearsal (update + rollback timing) was not performed; production was updated without it. The 032 timing on production data (C3.6) is not reported.

---

# ORIGINAL VERDICT (2026-12-10 ~21:00 UTC, kept unchanged)


**Audited build:** FnB1991/fnCtrl `1382fd72c8dfc311bce74d32a9eb91291c5484f5` = 2.12.0 (= origin/main), clean tree.
Packages `/mnt/project-files/releases/2.12.0/` (full ZIP byte-identical to `git archive 1382fd7`; update packages
2.11.1→2.12.0 and 2.11.2→2.12.0, unsigned). Audit date 2026-12-10. Read-only: nothing was fixed, committed or deployed.
Production was not accessed.

## VERDICT: **GO WITH CONDITIONS** (GO COM CONDIÇÕES)

Basis: no CRITICAL or HIGH finding was found in the code that was verified (authorization 115 probes × 5 personas,
session, SQL, XSS, CSRF, upload, SSRF, error handling, DB-failure atomicity, backup + restore, migration 032), and every
"OK" was challenged in `10-refutacao.md` without producing a HIGH. The verdict is *with conditions* because the
production-side facts that decide exposure and recoverability were NOT VERIFIED (production was out of scope), and the
update/rollback path and an encrypted-backup restore were not exercised for this release.

## Blockers — conditions that must be met before deploying (ordered by severity)

| # | Severity if the condition is false | Condition | How to close it (evidence to keep) | Source |
|---|---|---|---|---|
| 1 | HIGH | Production web root is `public/`, not the app root: `config.php`, `storage/backups/`, `storage/logs/`, `storage/secrets/`, `.git`, `sql/`, `tests/` are not reachable over HTTP. | From outside: `curl -sI https://cmr.fnsolutions.online/{config.php,storage/backups/,storage/logs/,storage/secrets/totp.key,sql/schema.sql,VERSION,.git/HEAD}` → all 404/403; save the output. | R6.1, R6.2, `06-exposicao.md` §6.1 |
| 2 | MEDIUM | A backup taken just before the update can actually be restored: decrypt an encrypted `.fncb` production backup with the offline private key and restore it into an **empty** database (`bin/fncontrol-restore.php <file> --target-db <empty_db> --yes`); CloudPanel backup present and copied off the server. | Keep the `RESTORE OK` output and the restore report JSON. | DEP-04, R8.2, `08-deploy.md` §8.3 |
| 3 | MEDIUM | The right package is signed: production version confirmed (2.11.1 or 2.11.2), the matching `fnctrl-update-<prod>-to-2.12.0` chosen, its SHA-256 compared with `SHA256SUMS.txt` before signing; deployment in a maintenance window with someone able to run "rollback latest files". Preferably rehearse the signed package + rollback once on the test site and note the duration. | Screenshot/console of the System update result and the SHA comparison. | DEP-03, R0.1, R8.4, DEP-01 |
| 4 | MEDIUM | Production configuration has no debug/fail-open flag: `config.php` without `app.debug` and without `admin_2fa_fail_open`; php.ini `display_errors=Off`, `expose_php=Off`; MariaDB version is a supported LTS (10.11 or 11.8); PHP 8.3+ (8.5 per notes). | `grep -nE "debug|fail_open" config.php`; `php -i \| grep -E "display_errors\|expose_php"`; `mariadb -V`. | R0.2, R9.1, `00-base.txt` debug table, `09-deps.md` |

## Findings that do not block (ordered by severity) — to be scheduled, not fixed in this audit

| # | ID | Severity | Finding | File |
|---|---|---|---|---|
| 1 | A-01 | MEDIUM (design, owner decision) | A non-admin user with `admin.users` can grant every non-admin permission (incl. exports, e-mail), create users and receive temporary passwords in clear → effectively all non-admin data. Admin boundary holds. | `03-autz.md` |
| 2 | INP-01 | MEDIUM | Loading photos are stored (file + history) for a shipment that does not exist (empty SH or future SH) → files pre-attached to a future SH, disk filling by any user with the photo permission. | `05-entrada.md` |
| 3 | EXP-02 | MEDIUM (design) | PHP-FPM user can rewrite the code tree (needed by self-update); any future file-write bug becomes persistent code change. | `06-exposicao.md` |
| 4 | LOG-04 | LOW | A password typed into the login field is stored in `login_attempts` for 30 days and shown for 15 minutes on the Users page to `admin.users` holders. | `10-refutacao.md` R7.2 |
| 5 | SES-01 | LOW | Admin sessions are exempt from the global "log everyone out" version. | `04-sessao.md` |
| 6 | A-03 | LOW | Licence-module refusals (pod, api, labels, analytics, verification, read-only) not exercised (trial). | `03-autz.md` |
| 7 | — | LOW | 5 routes without route-level permission rely on a single check in page/view. | `03-autz.md` |
| 8 | DEP-02 | LOW | Migration 032 is a COPY table rebuild with write lock on `scan_events` (0.87 s / 200k rows; inside maintenance). | `08-deploy.md` |
| 9 | DEP-05 | LOW | No down migrations; rollback = files only, DB restore as last resort (work after the backup lost). Documented. | `08-deploy.md` |
| 10 | ERR-01 | LOW | API answers "needs database update 030" when the database is down. | `07-erro.md` |
| 11 | ERR-02 | LOW | `Undefined array key "reason"` warning on revert without reason (`app/actions/shipments.php:43`). | `07-erro.md` |
| 12 | LOG-02 | LOW | Full exception incl. stack trace logged in TOTP paths. | `07-erro.md` |
| 13 | LOG-03 | LOW | POD links (with token) and search terms in nginx access logs. | `07-erro.md` |
| 14 | TX-01 | LOW | Files are written outside the DB transaction (orphans; sweep exists). | `07-erro.md` |
| 15 | SES-02 | LOW | Session file isolation on the shared CloudPanel server not inspected. | `04-sessao.md` |
| 16 | EXP-01 | LOW | nginx version disclosed; `server_tokens off` missing from the nginx example. | `06-exposicao.md` |
| 17 | EXP-03 | LOW | 569 group-writable code files / 775 runtime dirs from archive modes. | `06-exposicao.md` |
| 18 | DEPS-01 | LOW | PHP 8.3 is security-only, EOL 31 Dec 2027. | `09-deps.md` |
| 19 | DEPS-02/03 | LOW | PHP QR Code 1.1.4 (2010) and jsQR 1.4.0 (2021) unmaintained; CVE lookup not possible. | `09-deps.md` |
| 20 | — | LOW | Unescaped DB/file values in 4 places, not exploitable today (`integrity.php:65-66`, ids, enum class). | `05-entrada.md` |
| 21 | A-02, SES-03, LOG-01, EXP-04, DEP-01, LIKE wildcards | INFO | Single-tenant (no object ownership), SameSite=Lax, row values in error log, test password literal, CHANGELOG package line, `%`/`_` not escaped in some searches. | 03/04/05/06/07/08 |

## VERIFIED vs NOT VERIFIED (summary)

VERIFIED (with evidence file): package equivalence; PHPStan level 10 clean; gitleaks all branches (only test fixture);
dangerous-function grep; 115-probe authorization matrix + escalation + API token isolation; session lifecycle and
cookie flags; SQL non-literal review; XSS live probe (0 raw in 27 pages) + output review; CSRF on all write routes;
GET does not write; upload probe; SSRF 18 vectors; HTTP exposure (harness); permissions (harness); DB-down behaviour;
log content; DB-failure atomicity (fault injection); backup + restore with table checksums; migration 032 DDL algorithm
and timing; test suite 200/200 + lint 368/368 on MariaDB 10.11.

## NOT covered (explicit)

1. **Production**: nothing on cmr.fnsolutions.online was accessed — version, config.php, php.ini, vhost/docroot, file
   permissions, MariaDB version, Cloudflare/CloudPanel settings, logs, real data volume.
2. Update apply and automatic file rollback with the 2.12.0 packages; rollback duration (packages unsigned, no key).
3. Restore of an encrypted `.fncb` backup; `--files` archive restore; restore at production data size.
4. Behaviour behind Cloudflare (client IP, `trusted_proxies`, X-Forwarded-Proto, cookie handling).
5. Licence-gated refusals and read-only/blocked licence modes (harness on trial).
6. Revoked/expired API token refusal (live); REST body-parser fuzzing; SQL fuzzing; second-order injection fuzzing.
7. Idle-timeout behaviour with a page that polls; absolute 12 h limit and 2FA step timeout (live).
8. Custom roles other than `usermgr`; the 12 admin POSTs marked NOT-RUN in 03; every Settings sub-action.
9. SMTP header injection re-test; e-mail delivery; webhooks to a real receiver.
10. CVE database lookups (OSV blocked) and semgrep registry rules (blocked); dynamic scanning (DAST), load/performance,
    browser/UI testing, accessibility, mobile/PWA, printing output.
11. fnAdmin (licence/signing server), the installer repo, Cloudflare tunnel, and the legal pack (privacy, DPA, EULA).
12. Denial of service and rate-limit robustness beyond the login/POD limiters seen in code.

## Harness deviations that could bias results (from `00-base.txt`)

`admin_2fa_required=0` and `setup_wizard_pending=0`, test users inserted directly, admin password reset, test data
with XSS payloads, API enabled, loading photos enabled, MariaDB 10.11 (CI uses 11.8, prod unknown), self-signed TLS,
no Cloudflare in front, nginx from the shipped example (not CloudPanel's vhost). Side effects left in the harness only:
shipment NL2612-0004 cancelled (control run), shipment_files ids 2 and 3 (INP-01 probe), restore DB `fnrestore`.

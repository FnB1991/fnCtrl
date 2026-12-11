# 12 — Closing the conditions of 11-veredito.md

Instruction: Felipe, 2026-12-10 21:33 UTC ("12-condicoes.md — instrução de fechamento").
Audited build unchanged: `1382fd72c8dfc311bce74d32a9eb91291c5484f5` (2.12.0).
Rule: the verdict becomes GO only if C1–C4 are all PASS. No partial PASS closes a condition.
Status legend: PENDING (waiting for output), PASS, FAIL. No output is simulated in this file.

---

## C0 — Preconditions and limits

### Access mode: **PASTE MODE** (declared)

| Check | Result | Evidence |
|---|---|---|
| SSH to the production host from this session | **Not available.** This session runs in a cloud container with no SSH key or route to Felipe's server. | — |
| HTTPS to `cmr.fnsolutions.online` from this session | **Blocked** by the session network policy: 9/9 requests `connect_rejected, HTTP 403` at the agent proxy (no request reached the site; status `000`). | command below, run 2026-12-10 ~21:36 UTC |
| Consequence | Every production command is issued as a block for Felipe to run; Felipe pastes the raw output back; this file records it verbatim. | — |

```
$ for p in config.php storage/backups/ storage/backups storage/logs/ storage/secrets/totp.key sql/schema.sql VERSION .git/HEAD .git/config; do curl -sI -m 15 -o /dev/null -w "%{http_code} $p\n" https://cmr.fnsolutions.online/$p; done
000 config.php
000 storage/backups/
... (000 for all 9)
[agent-proxy] cmr.fnsolutions.online:443 — connect_rejected, HTTP 403 (this session's network settings don't allow this host) ×9
```

### Items Felipe must confirm (C0 cannot pass without them)

| # | Item | How | Status |
|---|---|---|---|
| C0.1 | Paste mode accepted; C2–C5: Claude validates, Felipe executes; C5 on Felipe's screen with Claude reading | Felipe 2026-12-10 21:37 UTC | **CONFIRMED** |
| C0.2 | Backup **private key** (offline) available on the computer that will decrypt | Felipe 21:37 UTC | **CONFIRMED** |
| C0.3 | fnAdmin signing available; instance recorded; key U1 in fnAdmin = U1 in `app/core/product.php` | Felipe 21:37 UTC (availability) + command C0-C (key match) | availability CONFIRMED; key match PENDING |
| C0.4 | Test site writes approved: **clean install** of the production base + sample data, no upgrade chain from 1.8.0; first confirm it is still 1.8.0 | Felipe 21:37 UTC (approval) + command C0-B | approval CONFIRMED; current version PENDING |
| C0.5 | Disk ≥ 20 % free | command C0-A | PENDING |
| C0.6 | No deploy in the last 2 h, nobody working on the host | Felipe confirms when running C0-A | PENDING (C0-A output) |
| C0.7 | Production is not already 2.12.0 | screenshot of the System update page (version shown there) | PENDING |

Commands to paste (SSH as `ubuntu`, read-only):

```bash
# C0-A — production host, read-only
SITE=/home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online
date -u; df -h /
who; last -n 5 | head -5
sudo -u fnsolutions-cmr ls -lt --time-style=full-iso $SITE/storage/updates/ | head -15
sudo -u fnsolutions-cmr ls -lt --time-style=full-iso $SITE/storage/backups/ | head -8
sudo -u fnsolutions-cmr test -f $SITE/storage/updates/maintenance.flag && echo "MAINTENANCE ON" || echo "maintenance off"
sudo mariadb -N -e "SELECT COUNT(*) AS scan_events_rows FROM $(sudo -u fnsolutions-cmr php -r '$c=require "'$SITE'/config.php"; echo $c["db"]["name"];').scan_events"   # size of the table migration 032 rebuilds
sudo -u fnsolutions-cmr find $SITE/storage/updates -maxdepth 3 -name "*.zip" -printf "%TY-%Tm-%Td %TH:%TM  %p\n" -exec sha256sum {} \;   # packages left by earlier updates, if any

date -u; hostname   # C0-B
# C0-B — test machine, read-only. Result so far (2026-12-10 21:47 UTC): the test install is on the separate host
# "fnctrl-staging" (no CloudPanel) at /home/ubuntu/fnctrl, VERSION 1.8.0, tree owned by orphan uid 1002/gid 1003 (770),
# nginx answers 404 for /login.php -> not serving. Still needed:
mariadb -V
```
The rehearsal server's MariaDB major must be aligned with production's (from C4) before C3.4.

### C0.3 — fnAdmin instance and key U1

Expected (from the audited code, `app/core/product.php`, function `product_update_public_keys()`):
`'U1' => 'dlqvZh2SqltFWH/niT/JGNSZP2UxczOLfkim0ICsN3A='` (comment "fnAdmin, created 2026-11-20").

fnAdmin facts used (FnB1991/fnAdmin `main`, read via GitHub API): `docker-compose.yml:10,19` mounts `/srv/fnadmin/keys`
read-only at `/keys` (`FNADMIN_KEYS=/keys`); `bin/fnadmin-sign-update.php` uses `update-U1.key`; key file = JSON
`{kind, kid, secret}` (`src/fnadmin-lib.php:12-20`). The command prints only the **public** key derived from it.

```bash
# C0-C — on the fnAdmin host (fnhost), read-only; prints no secret
date -u; hostname
docker ps --filter name=fnadmin --format '{{.Names}} {{.Image}} {{.Status}}'
docker exec fnadmin php -m | grep -i sodium
docker exec fnadmin php -r '
$f=getenv("FNADMIN_KEYS")."/update-U1.key"; $k=json_decode(file_get_contents($f),true);
$s=(string)($k["secret"]??""); $b=base64_decode($s,true); $enc="base64";
if($b===false){$b=base64_decode(strtr($s,"-_","+/"),true); $enc="base64url";}
if($b===false){echo "secret not decodable\n"; exit(1);}
$len=strlen($b);
if($len===SODIUM_CRYPTO_SIGN_SECRETKEYBYTES){$pk=sodium_crypto_sign_publickey_from_secretkey($b); $form="64-byte secret key";}
elseif($len===SODIUM_CRYPTO_SIGN_SEEDBYTES){$pk=sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($b)); $form="32-byte seed";}
else {echo "unexpected key length $len\n"; exit(1);}
echo $f," kind=",$k["kind"]??"?"," kid=",$k["kid"]??"?"," encoding=",$enc," form=",$form," public=",base64_encode($pk),PHP_EOL;'
```

On adjustment (2): in PHP, `sodium_crypto_sign_seed_keypair()` returns a **string** (96-byte key pair), not an
array, and `sodium_crypto_sign_publickey()` takes that string (PHP manual; checked here on PHP 8.3:
`gettype=string, strlen=96`, public key 32 bytes). `$kp["publickey"]` is the libsodium.js form and would fail in PHP,
so the branch stays as written.

Note: fnAdmin's own loader (`src/fnadmin-lib.php:17-18`) accepts only strict base64 of a 64-byte secret key and stops
with "Damaged key file" otherwise; the 32-byte / base64url branches are diagnostics only. Any form other than
"base64 + 64-byte secret key" means fnAdmin cannot sign with that file today → C0.3 FAIL.

PASS: `kid=U1` and `public=dlqvZh2SqltFWH/niT/JGNSZP2UxczOLfkim0ICsN3A=`. Also record the fnAdmin version shown in its panel footer.

Output: _(paste)_

Abort conditions (from the instruction): SSH inaccessible → replaced by declared paste mode, not an abort; offline key
unavailable; disk < 20 %; production already 2.12.0; someone working on the host now.

**STOP: no write of any kind (C2 onwards) before Felipe's "pode escrever". C5 only with an explicit "go".**

---

## Differences between the runbook and the real tools (must be reconciled before C2)

The runbook names commands that do not exist in fnCtrl 2.12.0 (`ls bin/` of commit 1382fd7). The commands in C1–C5
below use the real tools; nothing here changes code.

| Runbook says | Reality in 2.12.0 (file) | Used instead |
|---|---|---|
| `bin/fncontrol backup` | `bin/fncontrol-backup.php` (prints the file name; exit 0/1/2/3) | `php bin/fncontrol-backup.php` as the site user |
| `gpg --verify <PKG>.asc` | Packages are signed in fnAdmin: Ed25519 signature `manifest.sig` **inside** the ZIP; the server checks it against fixed key `U1` (`app/core/product.php`). There is no `.asc`. | `php bin/fncontrol-update-sign.php verify <signed.zip> dlqvZh2SqltFWH/niT/JGNSZP2UxczOLfkim0ICsN3A=` (same check as the server) |
| `sha256sum <PKG>` vs `SHA256SUMS.txt` | `SHA256SUMS.txt` lists the **unsigned** ZIPs. Signing adds `manifest.sig`, so the signed ZIP has a different hash. | sha256 of the unsigned ZIP vs `SHA256SUMS.txt` **before** signing; after signing, `unzip -p` `manifest.json` must be byte-identical to the unsigned one + signature verify |
| restore the `.fncb` | `bin/fncontrol-restore.php` **refuses** encrypted files. Decrypt off-server with `bin/fncontrol-backup-decrypt.php <key-file> <file.sql.gz.fncb>` (needs only PHP + sodium), then copy the `.sql.gz` (+ manifest, + decrypted files archive) to the server for the scratch restore, and delete it afterwards (plain customer data). | as described |
| `bin/fncontrol-restore.php --cleanup` "drop the drill DB at the end" | `--cleanup` only drops the tables a **failed** restore created. It never drops a database. | `DROP DATABASE cmr_drill_YYYYMMDD` (only after PASS; on FAIL keep it as evidence, as the instruction says) |
| tables `shipments_files`, "audit/events", "migrations" | real names `shipment_files`, `history` (append-only), `schema_migrations` | real names |
| "compare counts origin × destination" | The live DB keeps changing after the dump (`history`, `login_attempts`, `user_sessions`, `api_requests`), so live × restored differ by design — seen in the harness (`evidence/08-backup-restore.txt`: 2 tables differed only by rows written after the dump). The backup manifest records the exact row count per table at the consistent snapshot (`database.tables`). | **PASS predicate: restored counts == manifest counts for every table** (deterministic). Live counts are recorded as information only. |
| `bin/fncontrol maintenance on` | No CLI. Maintenance = file `storage/updates/maintenance.flag` (`app/core/auth.php:762`) or the Updates page; the updater turns it on itself. | Updates page, or `touch` the flag as the site user |
| `bin/fncontrol-update <PKG> --sha256`, `bin/fncontrol-update-status`, `bin/fncontrol migrate` | No CLI updater. Updates run only from **System › Updates** in the web UI (`app/actions/system-update.php` → `update_apply`, `app/core/system_updates.php:1124`), which does base check → maintenance → DB backup → verified file backup → swap → verify → migrations (032 runs automatically). | web UI; result shown on the page + `storage/logs/` |
| `bin/fncontrol-rollback-files` | No CLI. "Rollback latest files" button on the System › Updates page. | web UI |
| rollback: "restore the backup into the production DB" | The restore tool only writes into an **empty** database and never overwrites. Restoring production means: maintenance on → restore into a new empty DB → point `config.php` `db.name` to it (config change, needs approval) — or drop/recreate the prod DB (destructive). `ROLLBACK.md:5-17`: 2.12.0 → base is **files only**; migration 032 must stay (2.11.x works with it). | Rollback = files only; DB restore only if data is damaged, via new DB + config switch, with Felipe's approval |
| `git log -1` on staging after rollback | The test site is not a git checkout. | `VERSION` + System › Integrity screen + sha256 of the files listed in the package manifest |
| `bin/fncontrol-update --cleanup` after 24 h | Cleanup of old update backups/incoming is internal (`update_cleanup_old_backups` `system_updates.php:1391`), not a CLI flag. | leave as is; just delete the uploaded package copy |
| smoke "AWB PDF", "QR view" | fnCtrl prints **CMR** and pallet **labels** (no AWB). QR = POD QR on the CMR / scan page. | CMR PDF + labels PDF + scan page |

---

## C1 — Docroot (read-only) — PASS pending headers (Felipe's external run)

Run from any computer (or the server):

```bash
for p in config.php storage/backups/ storage/backups storage/logs/ storage/secrets/totp.key sql/schema.sql VERSION .git/HEAD .git/config storage/updates/ tests/ .env bin/fncontrol-restore.php; do curl -sI -o /dev/null -w "%{http_code} $p\n" https://cmr.fnsolutions.online/$p; done
```

PASS: all 403 or 404. FAIL: any 200 → propose vhost root `.../public` in CloudPanel, Felipe applies, rerun; still 200 → NO GO.

Result reported by Felipe (2026-12-10 21:42 UTC), run outside this session (his egress is not behind this proxy):
**11/11 → 404**; `config.php`, `.env`, `.git/HEAD` and `bin/*.php` answer the native nginx 404; non-existent paths fall
through `try_files` to `public/index.php`; a control asset answers 200 → web root is `public/`. Caveat stated by
Felipe: statuses were read from the rendered body, without headers. Raw output not pasted into this file.
Status: **PASS for the docroot predicate, pending the header run below** (Server / X-Powered-By). The auditor did
not observe these responses directly (proxy block, see C0).

Cloudflare sits in front, so a cached 404 could hide a recent exposure: every request carries a fresh query string,
and `cf-cache-status: HIT` makes that line invalid (counts as not observed).

```bash
# C1-H — headers through Cloudflare, cache-busted (read-only)
date -u
# the first path "" is the root: the ONLY expected 200 (or 302 to login); used for the header lines only
for p in "" config.php storage/backups/ storage/backups storage/logs/ storage/secrets/totp.key sql/schema.sql VERSION .git/HEAD .git/config .env bin/fncontrol-restore.php; do
  cb=$(date +%s%N); echo "== /$p?cb=$cb"
  curl -sI "https://cmr.fnsolutions.online/$p?cb=$cb" | grep -iE "^(HTTP|server|x-powered-by|cf-cache-status|strict-transport-security|content-security-policy|x-content-type-options)"
done

# C1-O — same against the origin, only if any line above shows cf-cache-status: HIT or is unclear (run on the prod host).
# ORIGIN_IP = the address nginx serves the site on (public/LAN IP, not loopback). With a Cloudflare Tunnel the origin may
# have no public IP for this hostname; then use the IP from "ss" and record that.
sudo ss -ltnp | grep -E ':(443|80)\s' ; ORIGIN_IP=<address from the line above>
for p in config.php storage/backups/ .git/HEAD .env VERSION; do
  echo "== origin /$p"; curl -skI --resolve cmr.fnsolutions.online:443:$ORIGIN_IP "https://cmr.fnsolutions.online/$p?cb=$(date +%s%N)" | grep -iE "^(HTTP|server|x-powered-by)"
done
```

PASS: every listed path except the root `/` is 403/404 with `cf-cache-status` other than HIT (or confirmed at the
origin); the root `/` is the only expected 200/302 and is used only for the header checks; no `X-Powered-By`;
`Server` is `cloudflare` or nginx without version (a version is EXP-01 LOW, not a FAIL).

Output: _(paste)_

## Adjustments accepted by Felipe (2026-12-10 21:37 UTC)

| # | Adjustment | Where |
|---|---|---|
| a | C2 is a **restore-integrity drill** only; the update + migration 032 + file rollback + 2.11.x still working on scan/POD/CMR screens becomes a **mandatory sub-item of C3** (test site). | C2, C3.4 |
| b | C2 checks the manifest against its own checksums and samples tables with `CHECKSUM TABLE`, not only row counts. | C2.5–C2.7 |
| c | Signature chain: sha256 of the **unsigned** ZIP vs `SHA256SUMS.txt` → sign in fnAdmin → `verify` → sha256 of the file uploaded to the server/UI == local signed copy. | C3.2 |
| d | Delete the plain `.sql.gz` and the `.fncb` copies at the end of the drill. | C2.9 |

Note on (b), stated so nobody over-reads it: the backup manifest is **not signed** and has no checksum of itself. What
exists: `database.sha256` (of the encrypted file), `database.plain_sha256` (of the decrypted dump), per-table row
counts and trigger list; `bin/fncontrol-restore.php` refuses the restore if the dump hash, any table count or the
triggers differ from the manifest (`app/core/restore.php:148-163`). Transport integrity of the manifest itself is
covered by recording its sha256 on the server and comparing it after every copy (C2.3).

## C2 — Restore-integrity drill (production server + Felipe's computer) — NOT STARTED (needs "pode escrever")

Writes in production, in this order only: one manual backup, one scratch database, restore into it, drop it.
No `--cleanup` on production backups, no DDL on the production database.

```bash
# C2.1 — production server: fresh manual backup (encrypted, because a public key is set)
SITE=/home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online
# "cd $SITE" (adjustment 5, item 1 of that list): ubuntu cannot cd into the site folder (project note); the PHP code chdir()s itself and
# bin/fncontrol-backup.php resolves every path from its own location, so the result is the same.
# public key configured? (must print "32 bytes ..."; anything else = backups are NOT encrypted -> stop and report)
sudo -u fnsolutions-cmr -H php -r 'chdir($argv[1]); require "app/core/bootstrap.php"; require_once "app/core/backup_crypto.php"; $k=backup_public_key(); echo $k===null?"no valid backup public key\n":strlen($k)." bytes, sha256 ".hash("sha256",$k)."\n";' "$SITE" || echo "key check failed"
date -u; sudo -u fnsolutions-cmr -H php $SITE/bin/fncontrol-backup.php; echo "exit=$?"
sudo -u fnsolutions-cmr ls -l --time-style=full-iso $SITE/storage/backups/ | tail -6
# use the set name printed above as SET, e.g. cmr-scheduled-YYYYMMDD-HHMMSS
SET=<set-name>
sudo -u fnsolutions-cmr sha256sum $SITE/storage/backups/$SET.*
sudo -u fnsolutions-cmr cat $SITE/storage/backups/$SET.manifest.json
# encrypted set + manifest copied to a folder ubuntu can read, for scp (no plain data in it)
sudo install -d -m 700 -o ubuntu /tmp/out && sudo cp $SITE/storage/backups/$SET.* /tmp/out/ && sudo chown ubuntu /tmp/out/* && sha256sum /tmp/out/*
```

```bash
# C2.2 — production DB: CHECKSUM of the sample right after the backup (record the time)
DBN=$(sudo -u fnsolutions-cmr php -r '$c=require "'$SITE'/config.php"; echo $c["db"]["name"];')
DBU=$(sudo -u fnsolutions-cmr php -r '$c=require "'$SITE'/config.php"; echo $c["db"]["user"];')
echo "db=$DBN user=$DBU"; date -u
sudo mariadb -e "CHECKSUM TABLE $DBN.schema_migrations, $DBN.roles, $DBN.role_permissions, $DBN.user_permissions, $DBN.users, $DBN.cmr_fields, $DBN.carriers, $DBN.customers, $DBN.shipments, $DBN.shipment_refs, $DBN.pallets, $DBN.shipment_files, $DBN.shipment_pod"
```

```bash
# C2.3 — Felipe's computer (holds the private key): copy, check, decrypt
#   needs a local copy of fnCtrl 2.12.0 (unzip fnctrl-2.12.0-full.zip, sha 046b45c7…3773) and PHP with sodium:
php -m | grep -i sodium
scp "ubuntu@<host>:/tmp/out/$SET.*" .        # quoted: the glob is expanded on the server, not locally
sha256sum $SET.*                             # must equal C2.1 for every file, manifest included
php bin/fncontrol-backup-decrypt.php /safe/place/fnctrl-backup.key $SET.sql.gz.fncb
php bin/fncontrol-backup-decrypt.php /safe/place/fnctrl-backup.key $SET.files.tar.gz.fncb   # if the set has one
sha256sum $SET.sql.gz                        # must equal manifest database.plain_sha256
php bin/fncontrol-backup.php --verify $SET.sql.gz   # from a 2.12.0 copy, manifest next to it. There is no --help: --verify is documented in the header (bin/fncontrol-backup.php:14) and handled at :25 (end marker, manifest hashes, row counts; no DB)
```

```bash
# C2.4 — back on the server: scratch DB, grant to the app user, plain dump readable only by the site user
D=cmr_drill_$(date -u +%Y%m%d_%H%M)
read CS CO < <(sudo mariadb -N -e "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='$DBN'")
echo "prod schema charset=$CS collation=$CO"
[ -n "$CS" ] && [ -n "$CO" ] || { echo "STOP: charset/collation of $DBN not read"; }
[ -n "$CS" ] && [ -n "$CO" ] && sudo mariadb -e "CREATE DATABASE $D CHARACTER SET $CS COLLATE $CO"
sudo mariadb -e "SELECT user,host FROM mysql.user WHERE user='$DBU'"      # grant only to the host forms listed
sudo mariadb -e "GRANT ALL ON $D.* TO '$DBU'@'<host from the line above>'"
# from Felipe's computer: scp $SET.sql.gz ubuntu@<host>:/tmp/out/   (the manifest is already in /tmp/out)
sudo install -d -m 700 -o fnsolutions-cmr /tmp/drill
sudo install -m 600 -o fnsolutions-cmr /tmp/out/$SET.sql.gz /tmp/out/$SET.manifest.json /tmp/drill/
sudo -u fnsolutions-cmr sha256sum /tmp/drill/*
```

```bash
# C2.5 — restore into the scratch DB (the tool refuses a non-empty target and never touches the live DB)
sudo -u fnsolutions-cmr -H bash -c "cd $SITE && time php bin/fncontrol-restore.php /tmp/drill/$SET.sql.gz --target-db $D --yes; echo exit=\$?"
sudo -u fnsolutions-cmr cat $(sudo -u fnsolutions-cmr ls -t $SITE/storage/logs/restore-*.json | head -1)
```

```bash
# C2.6 — counts: restored vs manifest, every table
sudo python3 - "/tmp/out/$SET.manifest.json" "$D" <<'PY'
import json,subprocess,sys
m=json.load(open(sys.argv[1]))["database"]["tables"]; bad=0
for t,n in sorted(m.items()):
    r=int(subprocess.check_output(["sudo","mariadb","-N","-e",f"SELECT COUNT(*) FROM `{sys.argv[2]}`.`{t}`"]).strip())
    print(f"{t:28} manifest={n:>8} restored={r:>8} {'OK' if r==n else 'DIFF'}"); bad+=r!=n
print("RESULT", "PASS" if bad==0 else f"FAIL ({bad} tables)")
PY
sudo mariadb -N -e "SELECT trigger_name FROM information_schema.triggers WHERE trigger_schema='$D'"
```

```bash
# C2.7 — CHECKSUM sample on the restored DB (compare line by line with C2.2)
sudo mariadb -e "DESCRIBE $DBN.history"   # confirm column names before using the query below (expected: id, ts, sh, event_type)
# if a non-hard table differs: history rows written in production between the snapshot and C2.2
#   sudo mariadb -e "SELECT id,ts,sh,event_type FROM $DBN.history WHERE ts >= '<manifest created_at>' AND ts <= '<C2.2 time>' ORDER BY id"
sudo mariadb -e "CHECKSUM TABLE $D.schema_migrations, $D.roles, $D.role_permissions, $D.user_permissions, $D.users, $D.cmr_fields, $D.carriers, $D.customers, $D.shipments, $D.shipment_refs, $D.pallets, $D.shipment_files, $D.shipment_pod"
```

```bash
# C2.8 — on PASS only: drop the scratch DB.  On FAIL: keep it as evidence and stop.
sudo mariadb -e "DROP DATABASE $D"
# C2.9 — on PASS only: delete the plain copies (server and Felipe's computer); the original .fncb set stays in
#        storage/backups. On FAIL keep them with the drill DB as evidence.
sudo rm -rf /tmp/drill /tmp/out
rm -f $SET.sql.gz $SET.files.tar.gz $SET.*.fncb $SET.manifest.json    # on Felipe's computer, after the result is recorded
```

PASS (all of): every sha256 equal across copies (C2.1 = C2.3, manifest included); decrypt OK; `plain_sha256` equal;
`--verify` OK; `RESTORE OK` with exit 0; C2.6 `RESULT PASS` (every table restored = manifest) and 2 triggers
(`history_no_update`, `history_no_delete`); C2.7 CHECKSUM sample against C2.2 (the sample excludes `history`, `login_attempts`,
`user_sessions`, `api_requests`; their completeness is covered by C2.6): **hard** tables `roles`, `role_permissions`,
`user_permissions`, `schema_migrations` must be equal, any difference = FAIL. Other sampled tables: a difference is
accepted when `history` has at least one row with `ts` between the manifest `created_at` and the C2.2 time; a difference
with no such history row → repeat C2.1–C2.7 once with a new backup; a second unexplained difference = FAIL. Anything else:
FAIL, NO GO, keep the drill DB.

## C3 — Version, signature chain, rehearsal on the test site — NOT STARTED

C3.1 Production version: read on **System › Updates** as admin (not `VERSION`). Choose the package:
`fnctrl-update-2.11.1-to-2.12.0.unsigned.zip` (sha `21298ba1…de5e`) **or** `fnctrl-update-2.11.2-to-2.12.0.unsigned.zip`
(sha `2f18b652…cd96`), never both (full hashes: `/mnt/project-files/releases/2.12.0/SHA256SUMS.txt`, `00-base.txt`).
The test site gets a clean install of **the same base** as production (2.11.2 full ZIP if prod = 2.11.2; 2.11.1 full ZIP if prod = 2.11.1).

C3.2 Signature chain (adjustment c):
```bash
sha256sum fnctrl-update-<base>-to-2.12.0.unsigned.zip && grep <same file> SHA256SUMS.txt   # equal
# sign in fnAdmin (Updates › Sign a release), download the signed ZIP
php bin/fncontrol-update-sign.php verify <signed.zip> dlqvZh2SqltFWH/niT/JGNSZP2UxczOLfkim0ICsN3A=
diff <(unzip -p <unsigned.zip> manifest.json) <(unzip -p <signed.zip> manifest.json) && echo "manifest identical"
unzip -l <signed.zip> | grep -E "config.php|\.env|storage/" || echo "no config/.env/storage inside"
sha256sum <signed.zip>    # record; the file uploaded to the test site and to production must have this hash
```

C3.3 Test site clean install (approved). Base full ZIPs verified 2026-12-10 ~21:45 UTC in this session:
`releases/2.11.1/fnctrl-2.11.1-full.zip` sha `cfbfff1e…f819e` and `releases/2.11.2/fnctrl-2.11.2-full.zip` sha `147743de…2c34`,
both `sha256sum -c` OK, content identical to `git archive a5cbda4` / `git archive 7230081` (0 diffs; VERSION 2.11.1 / 2.11.2).
Target decided by Felipe (2026-12-10 21:55 UTC): the **separate staging host without CloudPanel** (`fnctrl-staging`).
Consequence recorded: update/rollback timings measured there are indicative, not proof for the CloudPanel production.

Facts that shape the steps (C0-B): old tree `/home/ubuntu/fnctrl` (1.8.0) owned by orphan uid 1002 / gid 1003, mode 770,
nginx 404; `sudo -u` needs a name that exists in `getent passwd`, so the new tree gets a real owner. fnCtrl forces the
session cookie `__Host-fnc` with `secure => true` (`app/core/bootstrap.php:90,105`, no config switch) and the installer
wants an `https://` base URL, so the staging must be served over HTTPS or no login works.

Steps (Felipe runs, Claude validates each output):
1. Old tree and DB set aside, not deleted: `sudo mv /home/ubuntu/fnctrl /home/ubuntu/fnctrl-1.8.0-old` (DB `fncontrol_staging` stays untouched).
2. Real owner: `sudo adduser --system --group --home /srv/fnctrl-stg fnctrl-stg`; check `getent passwd fnctrl-stg`.
3. Tree: copy the base full ZIP, `sha256sum` against the line above, `sudo -u fnctrl-stg unzip -q <zip> -d /srv/fnctrl-stg`,
   `sudo -u fnctrl-stg mv /srv/fnctrl-stg/fnctrl-<base> /srv/fnctrl-stg/app`; site root = `/srv/fnctrl-stg/app/public`.
4. PHP-FPM pool for that user: `/etc/php/8.3/fpm/pool.d/fnctrl-stg.conf` with `user = group = fnctrl-stg`,
   `listen = /run/php/fnctrl-stg.sock`, `listen.owner = www-data`; `sudo systemctl reload php8.3-fpm`.
5. Database as MariaDB root: `CREATE DATABASE fnctrl_stg CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`
   `CREATE USER 'fnctrl_stg'@'localhost' IDENTIFIED BY '<typed>'; GRANT ALL ON fnctrl_stg.* TO 'fnctrl_stg'@'localhost';`
   (password typed at the MariaDB prompt, not on the shell command line).
6. Certificate: no public name points here, so a self-signed certificate for `127.0.0.1`
   (`openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=127.0.0.1" -addext "subjectAltName=IP:127.0.0.1" ...`).
7. New nginx vhost from `release/production/nginx-example.conf` of the base tree: `listen 443 ssl`, `server_name 127.0.0.1`,
   `root /srv/fnctrl-stg/app/public`, `fastcgi_pass unix:/run/php/fnctrl-stg.sock`; disable the old `fnctrl-staging` vhost;
   `sudo nginx -t && sudo systemctl reload nginx`.
8. Browser through SSH: `ssh -L 8443:127.0.0.1:443 ubuntu@<staging>`. Use a dedicated name on Felipe's computer
   (`/etc/hosts`: `127.0.0.1 fnctrl-stg.test`) → `https://fnctrl-stg.test:8443/`: `__Host-fnc` is host-scoped, so any other
   app on `https://127.0.0.1` would overwrite the staging session. Then the certificate (step 6) also carries
   `subjectAltName=DNS:fnctrl-stg.test,IP:127.0.0.1` (browsers ignore CN), the vhost `server_name fnctrl-stg.test 127.0.0.1`,
   and the install uses `--base-url=https://fnctrl-stg.test:8443`.
9. Install as the real owner, base URL matching the browser: `sudo -u fnctrl-stg -H php /srv/fnctrl-stg/app/bin/fncontrol-install.php --base-url=https://fnctrl-stg.test:8443`
   (interactive, DB password typed without echo; **no `--demo`**: the 3 shipments for the combined scan session are created in the UI).
10. Check before C3.4: `curl -skI https://127.0.0.1/login.php` → 200 with `set-cookie: __Host-fnc=...; secure`; sign-in works through the tunnel; System health green; `mariadb -V` major = production's (C4).

C3.5 MariaDB version divergence (recorded): harness and project notes 10.11; CI 11.8; production version comes from C4.
Assessment for migration 032 (`VARCHAR(32)` → `VARCHAR(1024)`, utf8mb4): 32×4 = 128 bytes uses a 1-byte length prefix,
1024×4 = 4096 bytes needs 2 bytes; InnoDB extends a VARCHAR in place only when the length-prefix size does not change,
so 032 is a COPY rebuild on both 10.11 (measured: `08-migration-032-algorithm.txt`) and 11.8 (reasoned from the same
rule, **not measured on 11.8**). The rehearsal server's MariaDB major must equal production's, or the C3 timing is
recorded as indicative only.

C3.4 Rehearsal (mandatory, adjustment a), timed: upload the signed package on System › Updates → result OK, version
2.12.0, `schema_migrations` contains `032_scan_events_group_scope.sql`, `scan_events.sh_expected` = `varchar(1024)` →
smoke (sign-in, Outbound, scan page combined session ≥ 3 shipments, POD page, CMR PDF, labels PDF) → "Rollback latest
files" timed → version back to base, System › Integrity OK, sha256 of the package's files equal to the base full ZIP →
on the base files with the 032 column still wide: scan page, POD page, CMR PDF work.
PASS: all of the above with both durations recorded. Update > 2× any earlier rehearsal or rollback > 5 min → window 60 min.

C3.6 Separate timing of migration 032. The test site holds only sample data, so its 032 time says nothing about
production. The representative measurement is on the C2 drill DB (production data, scratch database).
**Approved by Felipe 2026-12-10 21:55 UTC** with conditions: (a) runs between C2.7 and C2.8; (b) the real statement of
the migration file is used — `sql/migrations/032_scan_events_group_scope.sql` (sha256 `c6f5af36…2528` at 1382fd7) has
exactly one SQL statement, line 7: `ALTER TABLE scan_events MODIFY COLUMN sh_expected VARCHAR(1024) NULL;` (nullable, no
COLLATE clause, no other statement on `scan_events`; lines 1-6 are comments), so the whole file is timed; (c) `df -h /`
before and after, because the COPY rebuild uses disk on the production server; (d) the drill time is a **floor**: the
2× rule applies to it; (e) runs even if C2 is FAIL.
```bash
# on the production server, drill DB $D from C2.4; the file is taken from the signed package or the 2.12.0 full ZIP
unzip -p <signed-or-full.zip> sql/migrations/032_scan_events_group_scope.sql > /tmp/032.sql 2>/dev/null || unzip -p <full.zip> fnctrl-2.12.0/sql/migrations/032_scan_events_group_scope.sql > /tmp/032.sql
sha256sum /tmp/032.sql                       # must be c6f5af360773e176a1df774bc266ee9e8905bb4bf7b53a078584fef2be702528
sudo mariadb -N -e "SELECT COUNT(*) FROM $D.scan_events; SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$D' AND TABLE_NAME='scan_events' AND COLUMN_NAME='sh_expected'"
df -h /
time sudo mariadb $D < /tmp/032.sql; echo "exit=$?"
df -h /
sudo mariadb -N -e "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='$D' AND TABLE_NAME='scan_events' AND COLUMN_NAME='sh_expected'"
rm -f /tmp/032.sql
```
Above 5 min: 60-minute window mandatory, and the metadata lock is documented: the COPY rebuild holds a metadata lock
on `scan_events` and blocks writes to it (reads continue until the final swap) for the whole duration; the updater runs
it under maintenance mode, so no application write is expected, but the backup and licence crons still run then
(project note) and do not write `scan_events`.

## C4 — Production config (read-only) — PENDING

`php -i` on the command line shows the CLI ini, not the PHP-FPM pool that serves the site, so the FPM files are read too.

```bash
date -u; hostname
SITE=/home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online
sudo -u fnsolutions-cmr grep -nE "debug|fail_open|display_errors" $SITE/config.php
php -v | head -1
php -i | grep -E "^(display_errors|display_startup_errors|expose_php|zend.exception_ignore_args)"
ls /etc/php/*/fpm/php.ini 2>/dev/null
grep -HnE "^\s*(display_errors|display_startup_errors|expose_php)" /etc/php/*/fpm/php.ini
sudo grep -rHnE "display_errors|display_startup_errors|expose_php" /etc/php/*/fpm/pool.d/ 2>/dev/null
mariadb -V
sudo -u fnsolutions-cmr ls -l $SITE/storage/secrets/totp.key && sudo -u fnsolutions-cmr test -r $SITE/storage/secrets/totp.key && echo "readable by site user"
```

PASS: `app.debug` absent/false, `admin_2fa_fail_open` absent/false, `display_errors` and `display_startup_errors` Off for FPM and CLI,
`expose_php` Off, MariaDB 10.11 or 11.8 (supported LTS; CI uses 11.8), `totp.key` present and readable by the site user
(CloudPanel runs PHP-FPM as the site user). FAIL: any deviation → diff proposed, Felipe approves, item re-run.

Output: _(paste)_
## C5 — Deploy — NOT STARTED (needs explicit "go")


## Closing records (2026-12-11, reported by Felipe 2026-12-10 23:49 UTC)

- **R-06 closed 2026-12-11:** `bin/fncontrol-installer.php` moved out of the site tree to `/opt/fnctrl-tools/`, owner
  `root:root`, mode `500`, sha256 unchanged `c4df69cf…4862` (a copy is kept as evidence). The site user can no longer write it.
  Post-move check 2026-12-10 23:51 UTC: `/` → 302 (normal). System page as admin (23:51 UTC): loads; integrity lists only `bin/fncontrol-installer.php  Missing` (expected). The baseline is rewritten only by the next update (`app/core/system_updates.php:714`), so this one warning stays until then. **R-06 closed.**
- **Expected side effect:** `sha256sum -c CHECKSUMS-2.12.0.sha256` (and the integrity check in System health) now reports
  `bin/fncontrol-installer.php` as missing. This is expected and is not a build-identity failure: the file was never part of
  the audited code (3a).
- **K3:** three copies of the new backup private key, each verified by deriving the public key `wbNM…`: two local copies on
  the same machine (key file; local password manager, 2FA on, TOTP in a phone authenticator app, no recovery codes) and one on
  a USB drive; no cloud copy. New finding **R-07 LOW**: the key leaves the machine only on the USB drive (installer media).
- **R-08 (found 2026-12-10 23:54 UTC, HIGH):** the host's nightly job uploaded plaintext DB dumps and `config.php` +
  `storage/` tars (2FA key) to a plain OneDrive remote. Felipe chose "fix now"; host script replaced at 23:58 UTC with
  `r08-fix/fncontrol-backup.sh` (encrypted fnCtrl set only goes off-site; local plaintext stays on the host). Test run OK
  (`cmr-scheduled-20261211-005819`, 3 files, rclone check 0 differences). Rollback: `cp -p /root/fncontrol-backup.bak-20261211 /usr/local/bin/fncontrol-backup`.
  Open: the plaintext sets already in `onedrive:fnControl-backups` (keep/delete = owner decision); first unattended 02:00 run.
- **R-08 incident 2026-12-11 00:00–00:02 UTC:** the rollback line was run with the paste (history 1768), the old script
  came back, a test run uploaded one more plaintext pair (`20261211-0101`). Reinstalled 00:02:48 UTC; cron-environment
  run PASS (`cmr-scheduled-20261211-010248`, encrypted, 3 files checked). Lesson: never put a rollback command inside or
  right next to a block meant to be pasted.
- **Off-site restore drill PASS (2026-12-11 00:12 UTC, Felipe's PC, PHP 8.3 Windows):** `cmr-scheduled-20261211-010248.sql.gz.fncb`
  downloaded from `onedrive:fnControl-backups-encrypted`, decrypted with key copy 1 (`fnctrl-backup.key`) →
  `VERIFY OK`; sha256 of the plain dump `4c7911c105ffa0e4de141517a55b8505611789dcb41773c57c1573dafc97786a` = manifest
  `database.plain_sha256`. The off-site encrypted copy is restorable without the server. With this, deleting the old
  plaintext folder `onedrive:fnControl-backups` no longer removes the only readable off-site point (owner decision).

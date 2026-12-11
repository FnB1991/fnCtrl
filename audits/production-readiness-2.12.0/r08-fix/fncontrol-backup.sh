#!/bin/bash
# fnControl nightly backup (host job, /etc/cron.d/fncontrol-backup, 02:00 as root).
# R-08 fix 2026-12-11: nothing in plaintext leaves this host any more.
#   1) fnCtrl's own backup (DB + files archive incl. the 2FA key), encrypted to the backup public key set in
#      General Settings, run as the site user. Its manifest must say encrypted:true for every part, else no upload.
#   2) only that encrypted set is copied to OneDrive (separate folder), then checked; encrypted sets older than 15 days
#      are removed there. The old plaintext folder onedrive:fnControl-backups is no longer written or pruned.
#   3) local plaintext DB dump + config.php/storage tar, root-only, kept 7 days on this host, never uploaded.
set -euo pipefail
umask 077
export PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
SITE=/home/fnsolutions-cmr/htdocs/cmr.fnsolutions.online
SITEUSER=fnsolutions-cmr
DB=cmrweb
LOCAL=/root/fncontrol-backups/daily
REMOTE_ENC=onedrive:fnControl-backups-encrypted
HC_URL="__HC_URL__"
TS=$(date +%Y%m%d-%H%M)
FAIL=0

echo "== $(date) start"
mkdir -p "$LOCAL"
cd "$SITE"

# 1) fnCtrl encrypted set
set +e
NAME=$(runuser -u "$SITEUSER" -- php "$SITE/bin/fncontrol-backup.php")
RC=$?
set -e
echo "fncontrol-backup.php exit $RC: $NAME"
if [ "$RC" -ne 0 ] && [ "$RC" -ne 2 ]; then
  echo "ERROR: fnCtrl backup failed; nothing uploaded"; FAIL=1
elif [[ "$NAME" != *.sql.gz.fncb ]]; then
  echo "ERROR: fnCtrl backup is NOT encrypted ($NAME); nothing uploaded (is the backup public key set?)"; FAIL=1
else
  [ "$RC" -eq 2 ] && { echo "WARNING: files archive failed; uploading the database part"; FAIL=1; }
  BASE=${NAME%.sql.gz.fncb}
  MAN="$SITE/storage/backups/$BASE.manifest.json"
  if php -r '$m=json_decode((string)file_get_contents($argv[1]),true); $f=$m["files"]??null; $ok=is_array($m) && (($m["database"]["encrypted"]??false)===true) && (!is_array($f) || (($f["encrypted"]??false)===true)); exit($ok?0:1);' "$MAN"; then
    # 2) upload only the encrypted set, then verify
    if rclone copy "$SITE/storage/backups" "$REMOTE_ENC" --include "$BASE.*" \
       && rclone check "$SITE/storage/backups" "$REMOTE_ENC" --include "$BASE.*" --one-way; then
      echo "uploaded and checked: $BASE.* -> $REMOTE_ENC"
      rclone delete "$REMOTE_ENC" --min-age 15d || echo "WARNING: remote retention failed"
    else
      echo "ERROR: upload or check failed"; FAIL=1
    fi
  else
    echo "ERROR: manifest $MAN does not show every part encrypted; nothing uploaded"; FAIL=1
  fi
fi

# 3) local plaintext copies (this host only, root-only)
if mariadb-dump --defaults-extra-file=/root/.my.cnf --single-transaction \
     --routines --triggers --no-tablespaces "$DB" | gzip > "$LOCAL/db-$TS.sql.gz" \
   && gzip -t "$LOCAL/db-$TS.sql.gz" \
   && tar -czf "$LOCAL/files-$TS.tar.gz" --exclude='storage/updates/staging' -C "$SITE" config.php storage \
   && gzip -t "$LOCAL/files-$TS.tar.gz"; then
  echo "local plaintext copy: db-$TS.sql.gz files-$TS.tar.gz"
else
  echo "ERROR: local plaintext copy failed"; FAIL=1
fi
find "$LOCAL" -type f -mtime +7 -delete

if [ "$FAIL" -eq 0 ]; then
  [ -n "$HC_URL" ] && curl -fsS -m 10 "$HC_URL" >/dev/null || true
  echo "== $(date) OK"
else
  [ -n "$HC_URL" ] && curl -fsS -m 10 "$HC_URL/fail" >/dev/null || true
  echo "== $(date) FAILED"; exit 1
fi

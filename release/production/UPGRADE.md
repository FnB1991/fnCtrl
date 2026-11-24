# fnControl — upgrade an existing installation to 1.7.1

Use this for an installation that already runs fnControl **exactly 1.7.0**: the update engine (format 2 manifests)
checks every package against the installed tree's file hashes and refuses to apply unless the installed version
matches the package's declared `requires` version exactly. If your installation is on an earlier version, apply
the intermediate packages first, in order — do not expect this package to skip versions. If you are not sure what
version is actually installed and running (as opposed to what `VERSION` says), confirm with
`cat VERSION` and the System update page's integrity check before you start. For a new server, use `INSTALL.md`.

**1.7.1 contains no new SQL migration.** Pending migrations are therefore expected to be zero both before and
after.

## Before you start

1. Choose a quiet time. Users must not be saving shipments during the upgrade.
2. Make a **database backup** now, outside the server. The updater also writes a gzip dump to
   `storage/backups/` when it applies migrations, but that dump stays on the same server.
3. Copy `config.php`, the whole `storage/secrets/` folder (especially `totp.key`), and `storage/uploads/` to an
   offline location. Treat these copies as secrets.
4. Record the current version (Admin, footer shows "fnControl v1.7.0") and the SHA-256 of the package you will
   install (listed in `CHANGELOG.md`).
5. Tell users that the system will be in maintenance mode.

## Method A — signed update from the admin screens (recommended)

The built-in updater (System update page) accepts a ZIP only when its manifest is signed with the product key
(`product_update_public_keys()` in `app/core/product.php`). A package that is not signed by the supplier is refused.

1. Obtain the signed 1.7.1 package from the supplier. The signature is created with the supplier's own key
   (`bin/fncontrol-update-sign.php`), which is never stored on the server or in this repository.
2. Log in as an admin. Open the System update page (route `system-update`) and upload the ZIP. The updater validates the manifest, the signature,
   and every file's SHA-256 before it changes anything.
3. Confirm the admin password when asked. The updater enters maintenance mode, takes a database backup, copies the
   changed files with a verified backup of each original, and records the result.
4. If the updater reports a warning about the integrity baseline (CHECKSUMS), read it before you continue. Warnings
   are not failures, but record them.
5. Open the update-database page. It should show no pending migrations. Run it only if it lists some.
6. Leave maintenance mode from the same page (it asks for the admin password again).

## Method B — manual copy (only if Method A cannot run)

Use this only with a package whose SHA-256 matches the value published with the release, and only after you have made the backups above.
A manual copy **skips the updater's signature check and its file-level backup**, so be careful.

    cd /home/<site-user>/htdocs/<site>
    # 1. Turn on maintenance mode (manual toggle on the System update page, route `system-update`) and confirm no session is active.
    # 2. Keep the old tree:
    cp -a /home/<site-user>/htdocs/<site> /home/<site-user>/htdocs/<site>-backup-1.7.0
    # 3. Copy the release files over the tree. Do NOT copy config.php or anything under storage/.
    #    Replace: app/ bin/ lang/ sql/ public/ data/ docs/ and the root files listed in INSTALL.md section 3.
    # 4. Make sure storage/ and config.php are untouched:
    sha256sum config.php
    # 5. Check the files are readable by the PHP user, and that the release files are the expected version:
    cat VERSION        # must print 1.7.1
    php -l app/core/bootstrap.php
    # 6. Open the update-database page, then leave maintenance mode.

Then go to step 5 of Method A.

## Verify after the upgrade

- Footer shows `fnControl v1.7.1`.
- Login works, the admin 2FA prompt still works (TOTP secrets were not changed).
- A shipment can be opened, and the CMR and label PDFs print.
- The licence page (route `license`) shows the licence as before.
- `curl -sI https://<domain>/login.php` shows `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- Cron still runs both jobs (see `INSTALL.md` section 7).

## What this upgrade fixes

- **F-01** (IP addresses in `history` not removed after 90 days): the old cleanup job tried an `UPDATE` that
  silently failed against the append-only triggers. 1.7.1 truncates the IP at write time instead, so there is
  nothing left to clean up later. Rows written before the upgrade keep whatever IP precision they already had.
- **F-06** (a database failure during the session-revocation check let a revoked session through): now treated as
  unverifiable and refused (503), not as "session is fine".
- **A-09** (a licence-check failure, not just an expired licence, previously fell back to full access): now blocks
  immediately instead.
- A-10/A-11/A-12: a second HSTS layer in PHP itself, consistent error-display suppression on every entry point,
  and an extension preflight before an update is applied (see `SECURITY.md` for detail on all of the above).

## Known limits of this upgrade

- Upgrading does not change the 2FA key. If you restore an older backup, keep the key that matches the secrets in it.

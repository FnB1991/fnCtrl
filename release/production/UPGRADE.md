# fnControl — upgrade an existing installation to 2.1.1

Use this for an installation that already runs fnControl **exactly 2.1.0**: the update engine (format 2 manifests)
checks every package against the installed tree's file hashes and refuses to apply unless the installed version
matches the package's declared `requires` version exactly. If your installation is on an earlier version, apply
the intermediate packages first, in order — do not expect this package to skip versions; see
`docs/RELEASE_COMPATIBILITY.md` for the full list of supported hops. If you are not sure what version is actually
installed and running (as opposed to what `VERSION` says), confirm with `cat VERSION` and the System update page's
integrity check before you start. For a new server, use `INSTALL.md`.

**2.1.1 contains no new SQL migration.** It is a logic-only fix (see "What this upgrade adds" below); the
update-database page should show no pending migrations before or after this upgrade. The most recent migrations
on a fully up-to-date 2.1.0 installation are `024_saved_filters.sql`, `025_shipments_analytics_indexes.sql` and
`026_reports_permissions.sql` (introduced in 1.9.0) — do not expect any new one to appear.

## Before you start

1. Choose a quiet time. Users must not be saving shipments during the upgrade.
2. Make a **database backup** now, outside the server. The updater also writes a gzip dump to
   `storage/backups/` when it applies migrations, but that dump stays on the same server.
3. Copy `config.php`, the whole `storage/secrets/` folder (especially `totp.key`), and `storage/uploads/` to an
   offline location. Treat these copies as secrets.
4. Record the current version (Admin, footer shows "fnControl v2.1.0") and the SHA-256 of the package you will
   install (listed in `CHANGELOG.md`).
5. Tell users that the system will be in maintenance mode.

## Method A — signed update from the admin screens (recommended)

The built-in updater (System update page) accepts a ZIP only when its manifest is signed with the product key
(`product_update_public_keys()` in `app/core/product.php`). A package that is not signed by the supplier is refused.

1. Obtain the signed 2.1.1 package from the supplier. The signature is created with the supplier's own key
   (`bin/fncontrol-update-sign.php`), which is never stored on the server or in this repository.
2. Log in as an admin. Open the System update page (route `system-update`) and upload the ZIP. The updater validates the manifest, the signature,
   and every file's SHA-256 before it changes anything.
3. Confirm the admin password when asked. The updater enters maintenance mode, takes a database backup, copies the
   changed files with a verified backup of each original, and records the result.
4. If the updater reports a warning about the integrity baseline (CHECKSUMS), read it before you continue. Warnings
   are not failures, but record them.
5. Open the update-database page. It should show **no pending migrations** — 2.1.1 adds no new SQL migration. If it
   lists one, stop and compare it against `sql/migrations/` in this repository before running it; that is not
   expected for this release.
6. Leave maintenance mode from the same page (it asks for the admin password again).

## Method B — manual copy (only if Method A cannot run)

Use this only with a package whose SHA-256 matches the value published with the release, and only after you have made the backups above.
A manual copy **skips the updater's signature check and its file-level backup**, so be careful.

    cd /home/<site-user>/htdocs/<site>
    # 1. Turn on maintenance mode (manual toggle on the System update page, route `system-update`) and confirm no session is active.
    # 2. Keep the old tree:
    cp -a /home/<site-user>/htdocs/<site> /home/<site-user>/htdocs/<site>-backup-2.1.0
    # 3. Copy the release files over the tree. Do NOT copy config.php or anything under storage/.
    #    Replace: app/ bin/ lang/ sql/ public/ data/ docs/ and the root files listed in INSTALL.md section 3.
    # 4. Make sure storage/ and config.php are untouched:
    sha256sum config.php
    # 5. Check the files are readable by the PHP user, and that the release files are the expected version:
    cat VERSION        # must print 2.1.1
    php -l app/core/bootstrap.php
    # 6. Open the update-database page, then leave maintenance mode.

Then go to step 5 of Method A.

## Verify after the upgrade

- Footer shows `fnControl v2.1.1`.
- Login works, the admin 2FA prompt still works (TOTP secrets were not changed).
- A shipment can be opened, and the CMR and label PDFs print.
- The licence page (route `license`) shows the licence as before.
- `curl -sI https://<domain>/login.php` shows `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- Cron still runs both jobs (see `INSTALL.md` section 7).
- Admin → What's new shows the 2.1.1 entry about the two-factor sign-in throttle (admin-only item — a non-admin
  user will not see it).

## What this upgrade adds

- **SEC-01 fix: two-factor sign-in throttle.** `attempt_login()` (`app/core/auth.php`) used to clear the
  `login_attempts` failure counter as soon as the password verified, even while 2FA was still pending. Since wrong
  TOTP codes are recorded in the same table, someone who already had the password could keep that counter at zero
  by re-submitting the password, so the 5-failures/15-minute lockout never actually limited a sustained attempt at
  guessing the TOTP code. The counter is now cleared only after a complete sign-in (password, and a valid
  second-factor code when 2FA is enabled). This is a fix to an existing throttle's behaviour, not a new control,
  and it does not change the per-IP, per-login, or per-account thresholds described in `SECURITY.md`. No schema
  change; no change to the login form or to how TOTP itself is verified. See `tests/totp_login_flow_test.php` and
  `release/production/SECURITY.md`.

This upgrade contains **one security fix** (above). It does not change any database schema, any permission, or any
page layout.

## Known limits of this upgrade

- Upgrading does not change the 2FA key. If you restore an older backup, keep the key that matches the secrets in it.
- The login-throttle fix only takes effect going forward: failure counters already at zero when the upgrade is
  applied are not retroactively affected, and no historical `login_attempts` row is modified or deleted by this
  upgrade.

## Previous upgrades (historical)

The following covers the 1.7.3 → 1.8.0 upgrade and is kept for reference; it does not apply to an installation
already on 1.8.0 or later. See `docs/RELEASE_COMPATIBILITY.md` for the full table of supported upgrade paths
between historical versions.

**Known documentation gap (as of 1.8.0):** this section was last rewritten for the 1.7.0 → 1.7.1 upgrade and was
not updated when 1.7.2 or 1.7.3 shipped (confirmed by this project's own git history). If you are upgrading from
1.7.0 or 1.7.1, there is no dedicated, verified upgrade document for the intermediate hops in this repository —
do not assume a procedure for them from this file. Contact the supplier for the 1.7.1→1.7.2 and 1.7.2→1.7.3
packages and any instructions specific to them before proceeding.

1.8.0 contained one new SQL migration, `023_shipment_create_attempts.sql` (purely additive — a new table, no
change to any existing table or column), and added two features: dark mode (Settings → Appearance; a
browser-side `localStorage` preference, no schema change) and shipment-creation idempotency (a one-time token
claimed in the same transaction as the shipment write, to stop a double-click or a dropped-connection resubmit
from creating two shipments). It contained no security fix. `shipment_create_attempts` has no automatic
retention/cleanup; rows accumulate but have no effect on shipment creation or numbering, since each row is keyed
by a one-time token that is never reused once consumed — this is tracked as a known follow-up, see
`docs/RELEASE_COMPATIBILITY.md`.

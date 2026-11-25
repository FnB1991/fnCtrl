# fnControl — upgrade an existing installation to 1.8.0

Use this for an installation that already runs fnControl **exactly 1.7.3**: the update engine (format 2 manifests)
checks every package against the installed tree's file hashes and refuses to apply unless the installed version
matches the package's declared `requires` version exactly. If your installation is on an earlier version, apply
the intermediate packages first, in order — do not expect this package to skip versions. If you are not sure what
version is actually installed and running (as opposed to what `VERSION` says), confirm with
`cat VERSION` and the System update page's integrity check before you start. For a new server, use `INSTALL.md`.

**Known documentation gap:** this file was last rewritten for the 1.7.0 → 1.7.1 upgrade and was not updated when
1.7.2 or 1.7.3 shipped (confirmed by this project's own git history). If you are upgrading from 1.7.0 or 1.7.1,
there is no dedicated, verified upgrade document for the intermediate hops in this repository — do not assume a
procedure for them from this file. Contact the supplier for the 1.7.1→1.7.2 and 1.7.2→1.7.3 packages and any
instructions specific to them before proceeding.

**1.8.0 contains one new SQL migration: `023_shipment_create_attempts.sql`.** Pending migrations are therefore
expected to be **zero before** the upgrade and **one** (`023_shipment_create_attempts.sql`) applied **during** it —
do not be alarmed if the update-database page lists it; that is expected. The migration only adds a brand-new
table (`shipment_create_attempts`); it does not alter, rename, or drop any existing table or column. The dark-mode
feature itself remains a browser-side preference only (`localStorage`), with no database or schema change of its
own — see "What this upgrade adds" below for both features.

## Before you start

1. Choose a quiet time. Users must not be saving shipments during the upgrade.
2. Make a **database backup** now, outside the server. The updater also writes a gzip dump to
   `storage/backups/` when it applies migrations, but that dump stays on the same server.
3. Copy `config.php`, the whole `storage/secrets/` folder (especially `totp.key`), and `storage/uploads/` to an
   offline location. Treat these copies as secrets.
4. Record the current version (Admin, footer shows "fnControl v1.7.3") and the SHA-256 of the package you will
   install (listed in `CHANGELOG.md`).
5. Tell users that the system will be in maintenance mode.

## Method A — signed update from the admin screens (recommended)

The built-in updater (System update page) accepts a ZIP only when its manifest is signed with the product key
(`product_update_public_keys()` in `app/core/product.php`). A package that is not signed by the supplier is refused.

1. Obtain the signed 1.8.0 package from the supplier. The signature is created with the supplier's own key
   (`bin/fncontrol-update-sign.php`), which is never stored on the server or in this repository.
2. Log in as an admin. Open the System update page (route `system-update`) and upload the ZIP. The updater validates the manifest, the signature,
   and every file's SHA-256 before it changes anything.
3. Confirm the admin password when asked. The updater enters maintenance mode, takes a database backup, copies the
   changed files with a verified backup of each original, and records the result.
4. If the updater reports a warning about the integrity baseline (CHECKSUMS), read it before you continue. Warnings
   are not failures, but record them.
5. Open the update-database page. It should show exactly one pending migration,
   `023_shipment_create_attempts.sql`. Run it. The migration only creates a new table — it does not touch any
   existing data and is not expected to take more than a fraction of a second.
6. Leave maintenance mode from the same page (it asks for the admin password again).

## Method B — manual copy (only if Method A cannot run)

Use this only with a package whose SHA-256 matches the value published with the release, and only after you have made the backups above.
A manual copy **skips the updater's signature check and its file-level backup**, so be careful.

    cd /home/<site-user>/htdocs/<site>
    # 1. Turn on maintenance mode (manual toggle on the System update page, route `system-update`) and confirm no session is active.
    # 2. Keep the old tree:
    cp -a /home/<site-user>/htdocs/<site> /home/<site-user>/htdocs/<site>-backup-1.7.3
    # 3. Copy the release files over the tree. Do NOT copy config.php or anything under storage/.
    #    Replace: app/ bin/ lang/ sql/ public/ data/ docs/ and the root files listed in INSTALL.md section 3.
    # 4. Make sure storage/ and config.php are untouched:
    sha256sum config.php
    # 5. Check the files are readable by the PHP user, and that the release files are the expected version:
    cat VERSION        # must print 1.8.0
    php -l app/core/bootstrap.php
    # 6. Open the update-database page, then leave maintenance mode.

Then go to step 5 of Method A.

## Verify after the upgrade

- Footer shows `fnControl v1.8.0`.
- Login works, the admin 2FA prompt still works (TOTP secrets were not changed).
- A shipment can be opened, and the CMR and label PDFs print.
- The licence page (route `license`) shows the licence as before.
- `curl -sI https://<domain>/login.php` shows `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- Cron still runs both jobs (see `INSTALL.md` section 7).
- Settings → Appearance shows a Light/Dark/Automatic control, and switching it changes the theme immediately
  without a page reload. This is new in 1.8.0 (see below) — it did not exist in 1.7.3.

## What this upgrade adds

- **Dark mode.** Settings → Appearance lets each person choose Light, Dark, or Automatic (follows the device's
  `prefers-color-scheme`). The dark-theme CSS itself (`:root[data-theme="dark"]`, ~125 colour tokens) already
  shipped, tested, since 1.7.0 — it had no on/off control until now. The choice is stored in the browser
  (`localStorage`, key `fnctrl-theme`), not the database: it is per-browser, not per-account, and this upgrade
  makes **no schema change**. The theme is applied by a small external script (`assets/theme-init.js`, loaded
  before the stylesheet) so there is no flash of the wrong theme on load; it is an external file rather than
  inline because of this installation's Content-Security-Policy (`script-src 'self'`, no `unsafe-inline`).
- Two documentation corrections carried in the same package: `SECURITY.md`'s version header (was still showing
  1.7.1) and a rewritten `README.md` (removed references to files that no longer exist in this repository).
- **Shipment-creation idempotency.** The main "new shipment" form could, in rare conditions (a double-click, a
  browser "resend form" after a dropped connection, or a repeated request with no JavaScript), create two
  shipments from what the person experienced as one submission. The form now carries a one-time token; the server
  claims and records it in the same database transaction as the shipment itself (migration 023's
  `shipment_create_attempts` table), so a resubmission of the same attempt replays the original result instead of
  creating a second shipment. This is new protection, not a change to how shipments are normally created: the
  `sh`-numbering, reference modes, and every existing validation rule are unchanged. It is not a security fix.

This upgrade contains **no security fix**. If you are upgrading from 1.7.1 or 1.7.2 rather than 1.7.3 directly,
see the known documentation gap noted at the top of this file before you proceed — the fixes shipped in 1.7.2 and
1.7.3 are not re-described here.

## Known limits of this upgrade

- Upgrading does not change the 2FA key. If you restore an older backup, keep the key that matches the secrets in it.
- The dark-mode choice is stored per browser. It is not carried over between devices or browsers for the same
  account, and it is not backed up by the database backup this upgrade takes (it never leaves the browser).
- `shipment_create_attempts` has no automatic retention/cleanup yet (tracked as a known follow-up; see
  `docs/RELEASE_COMPATIBILITY.md`). Rows accumulate over time but have no effect on shipment creation, numbering,
  or any other feature — each row is keyed by a one-time token that is never reused once consumed.

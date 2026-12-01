# fnCtrl — upgrade an existing installation to 2.1.3

Two packages are built for 2.1.3. Use the one whose starting version matches the installation **exactly**: the update
engine (format 2 manifests) checks every package against the installed tree's file hashes and refuses to apply unless
the installed version matches the package's declared `requires` version exactly.

| Installed version | Package | Notes |
|---|---|---|
| **2.1.1** (production) | `fnctrl-update-2.1.1-to-2.1.3` | Also contains the 2.1.2 fixes (Carriers address layout, Analytics "By status" wording). |
| 2.1.2 | `fnctrl-update-2.1.2-to-2.1.3` | Only the 2.1.3 changes. |

If your installation is on an earlier version, apply the intermediate packages first, in order. Confirm what is
installed with `cat VERSION` and the System update page's integrity check before you start. For a new server, use
`INSTALL.md`.

**2.1.3 contains no new SQL migration.** The update-database page should show no pending migrations before or after
this upgrade. The most recent migrations remain `024_saved_filters.sql`, `025_shipments_analytics_indexes.sql` and
`026_reports_permissions.sql` (introduced in 1.9.0).

## Before you start

1. Choose a quiet time. Users must not be saving shipments during the upgrade.
2. Make a **database backup** now, outside the server. The updater also writes a gzip dump to
   `storage/backups/` when it applies migrations, but that dump stays on the same server.
3. Copy `config.php`, the whole `storage/secrets/` folder (especially `totp.key`), and `storage/uploads/` to an
   offline location. Treat these copies as secrets.
4. Record the current version (Admin, footer shows "fnControl v2.1.1" or "fnControl v2.1.2" before this upgrade)
   and the SHA-256 of the signed package you will install.
5. Tell users that the system will be in maintenance mode.

## Method A — signed update from the admin screens (recommended)

The built-in updater (System update page) accepts a ZIP only when its manifest is signed with the product key
(`product_update_public_keys()` in `app/core/product.php`). A package that is not signed by the supplier is refused.

1. Obtain the signed 2.1.3 package for your installed version from the supplier. The signature is created with the
   supplier's own key (`bin/fncontrol-update-sign.php`), which is never stored on the server or in this repository.
2. Log in as an admin. Open the System update page (route `system-update`) and upload the ZIP. The updater validates
   the manifest, the signature, and every file's SHA-256 before it changes anything.
3. Confirm with the admin password. The updater turns on maintenance mode, checks the installed tree against the
   package's `base`, replaces the changed files with a verified backup of each original, and records the result.
4. If the updater reports a warning about the integrity baseline (CHECKSUMS), read it before you continue. Warnings
   are not failures, but record them.
5. Open the update-database page. It should show **no pending migrations**. If it lists one, stop and compare it
   against `sql/migrations/` in this repository before running it; that is not expected for this release.
6. Leave maintenance mode from the same page (it asks for the admin password again).

## Method B — manual copy (only if Method A cannot run)

Use this only with a package whose SHA-256 matches the value published with the release, and only after you have made the backups above.
A manual copy **skips the updater's signature check and its file-level backup**, so be careful.

    cd /home/<site-user>/htdocs/<site>
    # 1. Turn on maintenance mode (manual toggle on the System update page, route `system-update`) and confirm no session is active.
    # 2. Keep the old tree:
    cp -a /home/<site-user>/htdocs/<site> /home/<site-user>/htdocs/<site>-backup-$(cat VERSION)
    # 3. Copy the release files over the tree. Do NOT copy config.php or anything under storage/.
    #    Replace: app/ bin/ lang/ sql/ public/ data/ docs/ and the root files listed in INSTALL.md section 3.
    # 4. Make sure storage/ and config.php are untouched:
    sha256sum config.php
    # 5. Check the files are readable by the PHP user, and that the release files are the expected version:
    cat VERSION        # must print 2.1.3
    php -l app/core/bootstrap.php
    # 6. Open the update-database page, then leave maintenance mode.

Then go to step 5 of Method A.

## Verify after the upgrade

- The footer shows `fnCtrl v2.1.3` and browser tab titles end in "· fnCtrl".
- Login works, and the admin 2FA prompt still works (TOTP secrets were not changed). Existing authenticator entries
  keep working; only new enrolments are labelled "fnCtrl".
- Outbound: open a pending shipment's scan page and scan (or type) one of its pallet codes; it is accepted as before.
  If the installation uses sequential shipment numbers with a hyphen (e.g. `NL2612-0001`), those pallets can now be
  scanned too.
- A shipment can be opened, and the CMR and label PDFs print.
- The licence page (route `license`) shows the licence as before.
- `curl -sI https://<domain>/login.php` shows `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`.
- Cron still runs both jobs (see `INSTALL.md` section 7).
- Admin → What's new shows the 2.1.3 entries.
- From 2.1.1 only: the 2.1.2 checks also apply (Carriers address on its own line; the Analytics "By status" footnote
  reads as one complete sentence).

## What this upgrade adds

- **Pallet scan with hyphenated shipment numbers.** `pallet_scan_parse()` (`app/core/scanning.php`) now accepts a
  pallet code whose shipment-number part contains hyphens (`NL2611-0001-P01`), as produced by sequential numbering
  and by typed manual shipment numbers. Before, every such scan was rejected as "not a pallet label". The code must
  still belong to an existing pallet, camera scans still need a valid HMAC token, and the wrong-shipment check is
  unchanged. Reference-based numbers (`NL2610370010`) behave exactly as before.
- **Installer `--demo`.** `install_demo_data()` now passes `cmr_date`; a demonstration install no longer stops with
  `SQLSTATE[22007]`. Affects new installations only.
- **Product name.** The interface shows **fnCtrl** instead of the legacy "fnControl" (footer, titles, licence and
  trial banners, setup wizard, privacy page, error pages, scan messages, What's new, TOTP label for new enrolments).
  Internal identifiers are deliberately unchanged, including the update-manifest `app` id, so future packages and
  existing licences keep working.

It does not change any database schema, any permission, or any calculation. See `release/production/SECURITY.md`.

## Known limits of this upgrade

- If your installation has a local customisation to `lang/*.php`, `app/core/render.php` or `app/core/scanning.php`,
  the updater's per-file hash check will flag that file as locally modified; resolve the conflict by hand rather than
  overwriting your customisation.
- Upgrading does not change the 2FA key or any session.

## Previous upgrades (historical)

**2.1.1 → 2.1.2 (historical):** CSS fix (`.carrier-address{display:block}`) and the Analytics "By status" footnote
wording (`report_status_formula`), no migration. Included in the 2.1.1 → 2.1.3 package.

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

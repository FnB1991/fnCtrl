# fnctrl — Project Context
Context document. **Not** operational instruction: engineering rules live in
`CLAUDE.md`; decisions and authorizations live in
`FNCTRL_ENGINEERING_DECISIONS.md`. Where this document and those disagree,
those prevail.

Evidence labels used below:
- **[V]** verified by static repository inspection on 2026-11-21
  (working copy, not production);
- **[H]** historical, taken from `PATCH_*.md` / `RELEASE_NOTES_*.md`;
  not re-verified against the code;
- **[U]** not verified.

> Repository inspection does not confirm the state of production.
> **Production state not verified by repository inspection.**

## 1. Identity and purpose
- Official brand presentation: **fnctrl**.
- [V] Product identity is fixed in code: `product_name()` returns
  `fnControl` (`app/core/product.php`); the interface top bar shows `fnCtrl`.
  Repository and package name: `fnb/fncontrol`. No commercial distinction
  between these names is implied.
- [V] Purpose: web system for a warehouse dispatch operation. It creates
  shipments, prints the CMR on pre-printed A4 forms, prints pallet labels
  with a QR code per pallet, and controls loading at the dock.
- [H] It replaces an Excel CMR workbook; first use is one warehouse in the
  Netherlands (`docs/SPEC.md` §1).
- [V] The Shipment Number (SH) is the key of every record. Automatic SH is
  derived from the first CRN (`sh_from_crn()` in `app/core/helpers.php`); a
  manual SH requires a reason.

## 2. Architecture
- [V] PHP without framework and without autoload (deliberate; see `CLAUDE.md`
  §1). `app/core/bootstrap.php` loads the core files with `require`.
- [V] Single entry point `public/index.php?p=<page>`. A route→permission table
  (`$routePerms`) is checked before the view in `app/views/<page>.php` is
  loaded; unknown pages fall back to `not-found.php`.
- [V] Separate entry points: `public/login.php`, `logout.php`, `privacy.php`,
  `image.php`. Document root is `public/`.
- [V] Layout:

| Path | Content |
|---|---|
| `app/core/` | domain and infrastructure (auth, db, shipments, documents, pdf, scanning, references, customers, licence, migrations, updates, totp) |
| `app/views/` | one PHP view per page, plus `partials/` |
| `app/Lib/` | third-party libraries: FPDF, QR |
| `app/data/` | `changelog.php`, CMR field positions CSV |
| `lang/` | `en.php`, `pt.php`, `nl.php` |
| `sql/` | `schema.sql` and `migrations/`: 23 files = 23 migrations, keyed by full file name; 22 distinct numeric prefixes (`009_cmr_carton_unit.sql` and `009_label_templates.sql` share `009`) |
| `bin/` | CLI: installer, 2FA reset, housekeeping, licence check, user protection, update signing, customer verification, test runner |
| `storage/` | runtime data (updates, migration journal, uploads, backups) |
| `tests/` | 124 `*_test.php` files, all run by `bin/run-tests.php` (`tests/*.php`); helper scripts in `tests/fixtures/` are not run directly |

- [V] Installer is CLI only (`bin/fncontrol-install.php`); `public/install/`
  does not exist.

## 3. Technology
| Aspect | Value | Evidence |
|---|---|---|
| PHP minimum (declared) | `>= 8.3` | [V] `composer.json` `require`; `phpstan.neon` `phpVersion: 80300`; updater refuses PHP < 8.3 |
| PHP 8.5 | mentioned only in the `composer.json` description text | [V] No code, test or config targets 8.5. Compatibility with 8.5 is **not established**. Raising the minimum is pending decision 9. |
| PHP in the inspected environment | 8.3.6 CLI | [V] development sandbox only |
| PHP extensions | pdo, mbstring, sodium | [V] `composer.json` |
| Database | MariaDB 11.8 | [V] declared in `CLAUDE.md`; [U] not inspected (no database in the inspection environment) |
| Hosting | CloudPanel; HTTPS through Cloudflare Tunnel; Varnish off | [H] `docs/SPEC.md` §1, `CLAUDE.md`; [U] current state |
| Static analysis | PHPStan level 4 configured; not installed in the inspected environment | [V] |
| Signatures | Ed25519 (libsodium) for licences and update packages | [V] `product.php` |
| UI languages | en, pt, nl | [V] `lang/` |

## 4. Modules and licensing
- [V] Plans: `cmr`, `cmr_labels`. Add-on modules: `dock` (requires
  `cmr_labels`), `verification` (`app/core/license.php`).
- [V] Names shown in the interface (`lang/en.php`): plan `cmr` = "fnCtrl
  Dispatch", plan `cmr_labels` = "fnCtrl Dispatch Plus". [H] Module names
  "Dock Control" and "Address Check" (`PATCH_v1.6.0.md`).
- [V] Without a valid licence the system runs in trial mode with all
  features. A valid licence gives a 30-day warning before expiry and 14 days
  of grace, then read-only. `loading.*` permissions require the `dock` feature.
- [V] Permissions are named strings checked per route
  (`shipments.view`, `loading.confirm`, `admin.updates`, …).

## 5. Existing features (by view)
[V] Pages present in `app/views/`:
- **Shipments:** new shipment / correction (`new`), list (`shipments`), SH
  detail, search, history, print documents (`print-docs`).
- **Documents:** CMR PDF with per-printer calibration (`page-setup`), label
  test; pallet QR content signed with HMAC-SHA256 (`app/core/helpers.php`).
  The table `label_templates` exists (migration 009) but no code in `app/`
  uses it.
- **Dock:** loading list and QR scanning (`loading`, `loading-scan`).
- **Master data:** customers (with review and online verification),
  carriers, references.
- **Administration:** users, settings, licence, password, TOTP 2FA, first-run
  setup, integrity check, database update, system update, changelog.

[V] Appearance settings present in code: system logo (`system_logo_path`)
and label logo (`label_logo_path`) only. No palette, accent-colour or
watermark setting exists.

## 6. Integrations found in code
Found in code only; **availability of these services is not verified** [U].

| Integration | Purpose | Location |
|---|---|---|
| fnAdmin licence endpoint `licence.fnsolutions.online/api/check.php` | online licence check | [V] `product.php`, `license_online.php` |
| EU VIES REST API | VAT number validation | [V] `customer_verification.php` |
| OpenStreetMap Nominatim | address lookup | [V] `customer_verification.php` |
| fnAdmin update signing | packages signed with key `U1`; verified on install | [V] `product.php`, `system_updates.php` |

[H] Since 1.5.0 a per-minute cron is required (`PATCH_v1.5.0.md`).

## 7. Update Engine
**Frozen.** Documented here for context only. Its operational readiness is
**not approved**; any change requires Felipe's explicit approval in a
specific task (see `FNCTRL_ENGINEERING_DECISIONS.md`).

Terminology: the **target installation** is the installation on which an
update is run (`update_root()`). The behaviour below describes what the code
does to the target installation. It is **not** evidence that any file in
production has been modified; production was not inspected.

[V] Existing architecture (`app/core/system_updates.php`, `update_apply()`):
- package = ZIP with `manifest.json` (SHA-256 of every file) and
  `manifest.sig` (detached Ed25519 signature; mandatory while a key is
  configured); rule `requires == VERSION`, new version must be greater;
- order: lock → maintenance mode → database backup → file backup → stage →
  swap files → deletions → remove installer → write `VERSION` → verify
  deployed files → run migrations → finalize;
- **database backup:** gzip SQL dump (`CREATE TABLE` + `INSERT`) in
  `storage/backups/cmr-before-migrations-*.sql.gz` of the target
  installation. There is **no database restore** in code; restoring is a
  manual operation;
- **file backup:** SHA-verified copy of every file of the target installation
  that the package changes or deletes, plus `inventory.json`, written before
  any file of the target installation changes;
- **automatic rollback** (`update_apply()`): files and `VERSION` only, on a
  failure **before** migrations start. Once migrations start, the automatic
  path never restores old files; a failed migration is not rolled back,
  maintenance mode stays on and the error reports the database backup;
- **manual "Revert"** (latest update only; requires `admin.updates` and the
  administrator's password):
  - allowed when the latest update is `applied` (completed, **including
    after its migrations ran**) or `rollback_incomplete`;
  - refused when the latest update is `migration_failed`, when it was
    already reverted, when no verified `inventory.json` exists (backups made
    before 1.6.1, incomplete or inconsistent), or when files changed after
    the update or the backup does not match its inventory (nothing changed;
    a report is written);
  - restores files and `VERSION` with maintenance mode on, each action
    revalidated by SHA. **Database migrations are not reverted:** after a
    Revert of an update that ran migrations, the previous code runs against
    the migrated schema. The interface states that migrations are not
    reverted.
- working directories `incoming`, `staging`, `backup`, `history` under
  `storage/updates/`; `update_safe_path` blocks `storage`, `install.lock`,
  `config.php`.

## 8. Version history
Sources and limits:
- `PATCH_*.md`, `RELEASE_NOTES_v1.2.0.md` and `CHANGELOG_*.md` in the
  repository root.
- Not every patch level has a file (for example, gaps in the 1.2.7 series).
- `app/data/changelog.php` stops at 1.3.0 and is **not** a complete history.
- `VERSION` = 1.6.0 [V].

[H] Summary from the first line of each file:

| Version | Theme |
|---|---|
| 1.0.x | first base: new shipment, branding |
| 1.1.0 / 1.1.1 / 1.1.2 | base release; administration; TOTP 2FA |
| 1.2.0 | first production release |
| 1.2.1–1.2.7 (pl1–pl25) | incremental patches; 1.2.7 ends with two-point calibration |
| 1.3.0 (pl1–pl11) | ends with company data removed from code |
| 1.4.0 (pl1–pl6), 1.4.1 | new-customer installer, setup wizard, demo mode, licence |
| 1.5.0 | online licence check |
| 1.6.0 | licence page redesign |

## 9. Current development state
- [V] Target 1.7.0 in development in the working copy; `VERSION` still 1.6.0.
- Dark mode:

| Step | State |
|---|---|
| DM-1 colour tokens | Completed and approved |
| DM-2 dark palette (CSS) | Completed and approved |
| DM-3 | Not authorized |
| DM-4 | Not authorized |

- [V] DM-2 is a CSS implementation only. Nothing sets `data-theme` in PHP, so
  the dark theme is **not functionally active** for users. Activation belongs
  to DM-3.
- [V] Code comments in `app/core/migrations.php` and
  `app/core/system_updates.php` reference "v1.6.1" and updater steps
  "1C.x" (for example 1C.1, 1C.2, 1C.3a, 1C.3b); `VERSION` is 1.6.0. These
  comments prove references to development work only. They do **not** prove
  approval, completion or release of that work, and its status is not
  recorded in `FNCTRL_ENGINEERING_DECISIONS.md`.
- Authoritative status: "Current Project Status" in
  `FNCTRL_ENGINEERING_DECISIONS.md`.

## 10. Constraints and dependencies
- Update Engine frozen; production out of scope; no packaging, release or
  deployment authorized (see `FNCTRL_ENGINEERING_DECISIONS.md`).
- [V] The working copy is not a Git repository.
- Recorded DM-3 dependencies (DM-2 Technical Plan Revision 6):
  - the login must use `public/assets/img/brand/fnctrl-mark-light.svg` in
    dark mode;
  - `data-theme` must be set in the 5 page heads (`render.php:12`,
    `render.php:61`, `public/login.php:61`, `public/privacy.php:11`,
    `public/index.php:127`).
- DM-4 acceptance items: PDF regression (Decision 6), Safari and Firefox,
  real screens.

## 11. Known divergences between `docs/SPEC.md` and code
`docs/SPEC.md` is a functional reference subordinate to `CLAUDE.md`. [V]
divergences:

| SPEC says | Code has |
|---|---|
| modules CMR / Labels / Shipments | plans `cmr`, `cmr_labels`; modules `dock`, `verification` |
| web installer | CLI installer only |
| `/scan` page | route `loading-scan` |
| 5 palettes, per-user light/dark, watermark | no palette or watermark setting; dark theme not active |
| core path `app/Core/`, function in `app/Core/sh.php` | `app/core/`; `sh_from_crn()` is in `app/core/helpers.php` |
| escaping helper `e()` as the convention | `h()` in `app/core/helpers.php:6` is the convention, the only direct HTML escaping implementation identified in the inspected directories (`app/core/`, `app/views/`, and `public/`); `e(string): string` in `app/core/helpers.php:360` also exists, as a wrapper that only calls `h()`, with no callers in `app/` or `public/` |

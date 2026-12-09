# fnCtrl — Product Specification

> The single reference for the business rules of fnCtrl. Anyone (person or AI) changing the code follows this
> document and does not change a rule described here without Felipe's approval. If something is not defined here,
> ask before inventing it.
>
> **Version 2.0 — 2026-12-05; header revised 2026-12-09 (2.11.0).** The business rules below were last revised for
> fnCtrl 2.3.0 (commit `57856b6`). Features added since (2.4.0–2.11.0: online update download, SMTP e-mail, REST API
> and webhooks with per-token isolation, seal number and loading photos, proof of delivery, backup format 2 and the restore tool) are described
> in `CHANGELOG.md`, `docs/API.md` and `release/production/`. Where those differ from this document, ask before
> changing either.
> Version 1.0 (2026-11-16, Portuguese) described the original design plan; it remains in the git history.
> `CHANGELOG.md` holds the per-release technical history. Proposals and future work are kept out of this document
> unless marked as such in §16.

---

## 0. Rules for contributors (read first)

1. Deliver complete files, never loose snippets, pseudo-code or "TODO" placeholders.
2. Follow the folder structure (§3), the table and column names (§10) and the existing core function names. Do not
   rename them.
3. Work only on the scope you were given. Do not change shared core files (`app/core/*`) beyond what the task needs.
4. PHP 8.3 with `declare(strict_types=1)`, no errors or warnings (production runs PHP 8.5, so code must work on
   both). PDO with prepared statements, CSRF check on every POST, escaped output (`h()`), permission checks
   on the server.
5. No Composer runtime dependencies, Node or build step. Third-party libraries live inside `app/Lib/` (FPDF, PHP QR
   Code) or `public/assets/vendor/` (jsQR), each with its original licence file; `third_party.json` and
   `LICENSES.md` list them.
6. No external CDN: CSS, JS and fonts are served locally from `public/assets/`. The Content Security Policy forbids
   inline scripts and inline event handlers.
7. Code, comments, identifiers, database objects, commits, branch names and technical documentation are in English.
   Interface text comes only from the language files (§13).
8. Database changes only through a new numbered migration in `sql/migrations/` (§10). Migrations must be
   idempotent.
9. Every change keeps `php bin/run-tests.php` green and adds tests for new rules.
10. At the end of each delivery, list the files created/changed, new migrations and new permissions, and how to test.
    Follow `docs/RELEASE_PROCESS.md` and `docs/VERSIONING_POLICY.md` for releases.

---

## 1. Product overview

fnCtrl is a web application for warehouse dispatch documentation and loading control. It replaced a CMR Excel
workbook and covers:

| Area | What it does |
|---|---|
| **CMR** | Creates the shipment and prints the CMR consignment note as a text layer on pre-printed A4 CMR forms, with printer calibration. |
| **Labels** | Pallet labels 152 × 102 mm with a signed QR code per pallet. |
| **Outbound (dock)** | Loading control: confirm loading per shipment or in batch, and pallet scanning on a phone or tablet so the right pallet goes on the right truck. |
| **Shipments** | Shipment list, detail page, correction, cancellation, reprint, history per shipment, global search. |
| **Customers / Carriers** | Master data with CSV import/export, customer address quality checks and optional online address verification. |
| **Analytics** | Operational reports with saved filters and CSV export (licensed module). |
| **Administration** | Users, roles and permissions, company settings, reference format, page setup, licence, signed updates, database migrations and backups, integrity check, system health, audit history. |

- Hosting: any PHP 8.3+ / MariaDB host; the reference setup is CloudPanel (Nginx + PHP-FPM). Document root is
  `public/`. Behind a reverse proxy or Cloudflare, client IP and HTTPS are taken only from configured trusted
  proxies (`trusted_proxies` setting; since 2.11.0 exact addresses or IPv4/IPv6 CIDR ranges, and `X-Forwarded-Proto`
  only from those proxies).
- Interface languages: English, Portuguese and Dutch. **CMR and pallet labels are always printed in English**
  (international documents); there is no document-language setting. Text typed by users is never translated.
- eCMR (electronic CMR): not implemented. Shipment data is stored completely so that it remains possible later.

---

## 2. Shipment number (SH)

**The shipment number (SH) is the key of everything.** Every record (references, pallets, QR codes, scans, prints,
corrections, cancellations, history) belongs to an SH. There is no shipment without an SH.

### 2.1 Reference format (per installation)
Each installation has its own reference format, stored as JSON in setting `ref_config`
(`app/core/references.php`). An administrator teaches it by typing three example references in
**General Settings › Reference Format**; `ref_infer()` derives the pattern. No reference format is hard-coded.

- **Segments**: `date` (YY + MM), `lit` (fixed text), `num` (digits), `alpha` (letters), `alnum` (digits with one
  embedded letter). An empty segment list means *free references* (anything accepted, SH always sequential).
- **`extra`**: when true, references that do not follow the pattern are accepted as additional references
  (`other`, e.g. a PO or order number).
- **Normalisation** (`normalize_crn()`): upper case, spaces, `-`, `_`, `.` and `/` removed. Example:
  `26-10-NNR-370010` → `2610NNR370010`.
- **Mode**:
  - `reference`: SH = `sh_prefix` + YY + MM + the last number after the date, taken from the **first**
    reference. Example with prefix `NL` and pattern `YYMM` + `NNR` + digits: `2610NNR370010` → `NL2610370010`.
    If the first reference matches the pattern in shape but a fixed-text block differs, the SH is built from the
    reference's last six characters with the current YYMM (`sh_from_reference_tail()`).
  - `sequential`: SH = `sh_prefix` + YYMM + `-` + 4-digit monthly counter, e.g. `NL2611-0001`.
- Installations from before 1.4.0-pl5 with no `ref_config` learn the format once from their stored shipments.
- `sh_prefix` is a company setting (default `NL`): 1 to 4 capital letters A–Z, checked in the setup wizard and in
  General Settings.

### 2.2 Manual SH
When the first reference does not follow the format, or there is no reference, the user can choose
"Create manual SH" instead of being blocked.

- Requires `shipments.create`. A reason of 5–200 characters is mandatory.
- Two options:
  1. **System sequence**: `sh_prefix` + YYMM + `M` + 4-digit monthly counter, e.g. `NL2611M0001`.
  2. **Typed**: 3–20 characters `[A-Z0-9-]`, upper-cased. It may not look like an automatic SH (`prefix` + 5 or
     more digits, or `prefix` + 4 digits + `-` + digits) and may not exist already.
- Sequential and manual numbers share the `sh_counters` table (one row per YYMM). The counter is read with
  `SELECT … FOR UPDATE` inside the shipment transaction, so a failed save does not consume a number.
- The shipment gets `sh_mode = 'manual'`; the reason is stored in `shipments.manual_reason` and in the history
  (event `SH Manual Created`). The interface shows a "Manual" badge.
- A manual SH never changes during corrections.

### 2.3 References
- A shipment has 0 to 10 references (0 only with a manual SH). Values are upper-cased, maximum 40 characters.
- Each reference is classified automatically:
  - `crn`: follows the installation's pattern. Stored normalised and **unique in the system forever**: a reference
    already used by another SH (active or cancelled) is refused. Uniqueness is enforced in the transaction and by
    the unique index on the generated column `crn_unique`.
  - `other`: any other text (when `extra` is on). Not unique; stored as typed. Printed as typed.
- The same `crn` twice in one shipment is refused.
- **Amazon rule**: when the consignee name contains `amazon`, `amzn` or `amz` (case-insensitive), a PO field is
  shown and is mandatory for every reference. For other customers the PO is hidden and stored empty.

### 2.4 Weight and quantities
- Pallets: 1–99. Quantity: whole cartons, 0–9,999,999.
- **Gross weight only** is required: greater than 0, two decimals, printed in CMR box 11.
- `net_kg_manual` is optional, never calculated, may not exceed the gross weight, and is printed only when filled.

---

## 3. Folder structure

```
/                       (site root)
├─ public/              ← the only public folder (document root)
│  ├─ index.php         ← single front controller (?p=<route>); every page and JSON endpoint goes through it
│  ├─ login.php, logout.php, privacy.php, image.php, health.php
│  ├─ site.webmanifest, favicons, robots.txt
│  └─ assets/           ← app.css, app.js and one script per screen, fonts/, img/, vendor/jsQR
├─ app/
│  ├─ core/             ← bootstrap, db, auth, permissions, TOTP, passwords, render (layout, i18n), helpers,
│  │                       references (SH rules), shipments, planned_transport, scanning, documents/pdf,
│  │                       customer_quality, customer_verification, reports, history_text, licence,
│  │                       system_updates, migrations, backup_crypto, timezone, error handling
│  ├─ views/            ← one view per route (dashboard, new, shipments, detail, loading, loading-scan,
│  │                       print-docs, customers, customers-review, carriers, users, settings, references,
│  │                       page-setup, history, reports, search, licence, system-update, update-database,
│  │                       integrity, system-health, changelog, password, setup) + partials/
│  ├─ data/             ← changelog.php (in-app "What's new"), cmr_field_positions_mm.csv (CMR positions)
│  └─ Lib/              ← FPDF, PHP QR Code (with their original licences)
├─ lang/                ← en.php, pt.php, nl.php
├─ sql/                 ← schema.sql + migrations/NNN_name.sql
├─ data/ (cmr_field_positions_mm.csv)   ← original positions file, used by migrations
├─ bin/                 ← CLI: installer, update build/sign, backups and backup key, housekeeping,
│                          licence check, 2FA reset, protect user, customer verification, test runner
├─ storage/             ← writable, blocked from the web: backups, updates, secrets, verification, migrations
├─ tests/               ← PHP test suite (runs on SQLite) + JS and Python checks
├─ docs/                ← this SPEC, release process, versioning policy, incident and audit records
└─ config.php           ← written by the installer, outside public/, never committed
```

---

## 4. Users, roles and permissions

### 4.1 Model
- System roles: **Admin**, **Operator**, **Viewer**. Administrators can create custom roles. Each role has a
  permission matrix (`role_permissions`), and each user can have per-user overrides (`user_permissions`).
- Effective permission = licence gate (§14) → Admin role (always allowed) → user override → role matrix → default.
- A permission that depends on another is only effective together with it.

### 4.2 Permission catalogue and defaults

| Permission | Depends on | Default (Operator / Viewer) |
|---|---|---|
| `dashboard.view` | — | ✓ / ✓ |
| `shipments.view` | — | ✓ / — |
| `shipments.create` | — | ✓ / — |
| `shipments.assign_responsible` | `shipments.create` | — / — |
| `shipments.print` | `shipments.view` | ✓ / — |
| `shipments.correct` | `shipments.view` | ✓ / — |
| `shipments.cancel` | `shipments.view` | ✓ / — |
| `shipments.export` | `shipments.view` | — / — |
| `shipments.email` (2.8.0, "Email CMR") | `shipments.print` | — / — |
| `loading.view` | — | ✓ / — |
| `loading.confirm` | `loading.view` | ✓ / — |
| `loading.assign_responsible` | `loading.confirm` | — / — |
| `loading.manual_entry` | `loading.confirm` | ✓ / — |
| `customers.view`, `customers.edit` | edit needs view | ✓ / — |
| `customers.export` | `customers.view` | — / — |
| `carriers.view`, `carriers.edit` | edit needs view | ✓ / — |
| `carriers.export` | `carriers.view` | — / — |
| `history.view` | — | ✓ / — |
| `reports.view` / `reports.export` | export needs view | — / — |
| `admin.users`, `admin.settings`, `admin.updates`, `admin.database`, `admin.integrity`, `admin.page_setup` | — | — / — |

Admin has every permission. Rules on top of the catalogue:
- Cancelling a **Loaded** shipment requires the Admin role.
- Customer review, merge and bulk verification require the Admin role.
- Downloading a database backup requires the Admin role and the account password again.
- A non-admin user manager cannot assign a role that carries any `admin.*` permission, nor edit, reset or delete a
  user who holds one.
- Without `*.assign_responsible`, the server records the signed-in user as the responsible person ("Recorded by" on
  a new CMR, "Loaded by" on loading).
- A login is unique and is never reused: the login of a deleted user stays reserved, so the history never mixes two
  people. Screens show the person's display name; the login is secondary information (shown on hover).

### 4.3 Authentication and sessions
- Passwords: minimum 10 characters, letters and digits, maximum length enforced, common passwords refused. Hashed
  with Argon2id (bcrypt cost 12 when Argon2id is unavailable); hashes are upgraded on sign-in.
- Sign-in throttling per IP and per login over a 15-minute window, with progressive delays.
- An administrator reset creates a temporary password that must be changed at the next sign-in. Changing a password
  signs out the user's other sessions.
- **Two-factor authentication (TOTP)**, optional per user, with encrypted secrets, a "trusted device" cookie and a
  lockout after repeated wrong codes. If the 2FA key file is missing, admin sign-in is refused rather than
  bypassed. `bin/fncontrol-2fa-reset.php` resets a user's 2FA from the command line.
- Sessions: idle timeout (`session_idle_minutes`, 5–480, default 60) and absolute limit (`session_max_hours`, 1–24,
  default 12), with a keep-alive and a visible countdown. Server-side session records allow revoking sessions.
- Operating time zone: `config.php` `app.timezone` (default `Europe/Amsterdam`), applied everywhere through
  `app_timezone()`. Database timestamps are stored in UTC.

---

## 5. Shipment status and lifecycle

- `cmr_status`: `Printed` | `Cancelled`.
- `loading_status`: `Pending` | `Loaded`. (`Partial` exists in the column definition and in report filters, but the
  current code never sets it.)
- **Create**: saving a New CMR creates the shipment, its references and its pallets in one transaction. A create
  token makes a double submit idempotent (`shipment_create_attempts`).
- **Correction** (`shipments.correct`): refused when the shipment is Cancelled or Loaded, and refused when someone
  else changed the shipment after the form was opened (expected revision check). The save compares old and new
  values and logs each change as `field: old → new`.
  - A change to any printed field (including planned carrier = box 16 and customer VAT) → `rev + 1` and
    `cmr_date` = today.
  - A change limited to planned pickup date, driver or plates → saved in place, same revision and date, history
    event `Planned transport updated`.
  - No change → "No changes to save".
  - The revision is shown beside the SH in the interface but is never printed on the CMR.
- **Cancellation** (`shipments.cancel`, reason required): a cancelled SH stays reserved forever and cannot be
  reactivated; its references stay reserved. A Loaded shipment can only be cancelled by an Admin
  (`Cancelled After Loading`).
- **Revert loading** (`loading.confirm`, reason required): Loaded → Pending, loading data cleared,
  `Loading reverted` in the history.
- **Reprint window**: documents can be reprinted for shipments printed within `reprint_search_days` (default 90).
- **Overdue shipments**: the Dashboard lists Pending shipments older than `stale_pending_days` (default 2).

### 5.1 Planned transport (optional, since 2.2.0)
`planned_pickup_date`, `planned_driver_name` (≤ 100), `planned_truck_plate` and `planned_trailer_plate` (≤ 40,
normalised: trimmed, inner spaces collapsed, upper case). Shown on screens and on Outbound. **Not printed on the
CMR.**

---

## 6. Pallets and QR codes

- Saving a shipment with N pallets creates N rows in `pallets` (`pallet_no` 1..N, status `active`).
- Pallet code: `{SH}-P{nn}` with 2 digits (3 when N > 99), e.g. `NL2610370010-P01`, `NL2611-0001-P01`.
- **QR content**: `{code}.{token}`, where `token` = first 6 base32 characters of
  `HMAC-SHA256(app_secret, code)` (`pallet_token()`). Example: `NL2610370010-P01.K7Q2MX`.
  - The QR contains no customer name or address.
  - The token rejects forged or mistyped codes.
  - `app_secret` lives in `config.php` (at least 32 characters) and is never rotated automatically, because that
    would invalidate every printed label.
- When a correction lowers the pallet count, the extra pallets become `void`; scanning a void label is refused.
  Raising the count creates or reactivates pallets.

---

## 7. Loading control (Outbound and scan page)

Licensed module `dock` (§14). Goal number one: **make sure the right pallet goes on the right truck.** The scan
order does not matter, but it is recorded.

### 7.1 Outbound page (`loading`)
- Lists Pending shipments (up to 300, searchable) with planned transport details and the scan progress
  "x / y scanned".
- **Confirm loading** (single or batch for fully scanned shipments): actual carrier (from the carrier list or
  typed), truck plate, notes and loading time (local time, not in the future by more than 5 minutes, not older than
  7 days, not before the CMR print time). A shipment with unscanned pallets needs an explicit confirmation and is
  recorded as `Loaded with unscanned pallets`.

### 7.2 Scan page (`loading-scan`)
1. Choose one shipment, or several shipments for a combined scan session.
2. The screen shows the SH, customer and carrier, the camera viewfinder, an `x / N` counter with progress bar and
   the pallet list.
3. Result of each scan:
   - `ok`: pallet of this shipment, not yet scanned → success feedback; `scanned_at`, `scanned_by`, `scan_seq` and
     `scan_source` are recorded.
   - `duplicate`: already scanned; nothing is recorded again.
   - `wrong_shipment`: pallet of another shipment → full-screen red **DO NOT LOAD** warning with alert sound and
     long vibration, showing the shipment it belongs to.
   - `invalid`, `invalid_token`, `unknown`, `void`, `not_pending`: red message with the reason.
4. When every pallet is scanned, the user confirms loading (§7.1).
5. "Cancel scan session" resets the shipment's pallets to not scanned; `scan_events` keeps the audit trail.

Technical rules:
- Camera decoding with jsQR (served locally). The camera is allowed by `Permissions-Policy` on this page only.
- **Manual entry** of a full pallet code (no token) requires `loading.manual_entry`; without it the entry is
  treated as a camera scan and needs the token. Entering only a pallet number is not accepted.
- JSON endpoint `?p=loading-scan-api` (POST + CSRF). Every scan carries a UUID `client_event_id`; retries with the
  same id are idempotent, and the same id with different data is refused. Bad requests return 422; transient
  failures return 503 so the browser keeps the scan queued and retries it.
- A queued scan is only sent for the user who made it (409 on a different signed-in user). The queue lives in the
  browser session; there is no offline service worker.
- Every scan, including wrong ones, is stored in `scan_events`.

---

## 8. Screens

1. **Dashboard**: counters (pending, loaded today, CMRs today, cancelled, …), overdue list, rankings; optional
   period comparison for users with `reports.view`.
2. **New CMR**: customer autocomplete (snapshot editable for this shipment; optionally saved as a new customer),
   up to 10 references (+ PO for Amazon) with live SH preview and "Create manual SH", pallets, cartons, gross weight,
   optional net weight, goods (default "Computer parts"), planned carrier, up to 4 instruction lines (box 13), CMR
   date (default today), planned transport, responsible user (with permission). Street, postcode/city and country
   of the consignee are required.
3. **Shipments**: searchable, filterable list with CSV export (permission). Actions: view, print, correct, cancel.
4. **Shipment detail**: data, pallets with scan status, history timeline.
5. **Print documents**: one page to print the CMR, the labels or both.
6. **Outbound** and **scan page** (§7).
7. **Customers** and **Carriers**: CRUD, search, CSV import/export. Customers include the review queue (§9).
8. **Global search** across shipments, references, customers and carriers.
9. **Reports** (Analytics, §11).
10. **Administration**: Users (with role/permission matrix), General Settings (tabs Company, Reference Format,
    System, Licence, Email, API, Updates, Database, Integrity, System Health), Page Setup (CMR and Label), History.
11. **Incoming orders** (2.8.0, `shipments.create`): shipments received through the integration API wait here; "Check
    and print" opens them in New CMR, saving links the order to the new shipment; "Reject" sends a reason back. Reached
    from the Shipments page when the API is on or orders are waiting.
12. **What's new** (in-app changelog) and **Change password**.

Layout is responsive from 390 px phones to desktop; light, dark and automatic theme per user.

---

## 9. Customer data quality

- Addresses are normalised on save (comma spacing, postcode/city format per country, country ISO code).
  `customer_auto_normalize`, `customer_auto_reuse` and related settings control the automatic steps.
- Possible duplicates and suggested corrections go to a **review queue** (`customer_review_items`); an Admin
  accepts, rejects or merges. Automatic changes are recorded in the history and can be undone.
- **Online verification** (licensed module `verification`, setting `verify_customers_online`) checks addresses
  against OpenStreetMap Nominatim with throttling and an automatic pause on rate limits. Bulk verification runs in
  small batches (Admin only, `customer_bulk_verify`); `customer_reverify_days` controls re-checks.

---

## 10. Database

MariaDB, `utf8mb4`, InnoDB. `sql/schema.sql` is the base schema; every later change is a migration in
`sql/migrations/` (001–030 in 2.8.0), tracked with checksums in `schema_migrations`. Migrations run from
**General Settings › Database** after an automatic backup.

Tables: `users`, `roles`, `role_permissions`, `user_permissions`, `user_sessions`, `trusted_devices`,
`login_attempts`, `customers`, `customer_review_items`, `carriers`, `shipments`, `shipment_refs`, `pallets`,
`scan_events`, `sh_counters`, `shipment_create_attempts`, `saved_filters`, `settings`, `history`,
`schema_migrations`, `password_links`, `api_tokens`, `api_requests`, `api_inbound`, `webhook_deliveries` (2.8.0),
plus `cmr_fields` and `label_templates` (created by early migrations; the CMR layout is
currently read from the CSV file, see §12.1).

Key rules:
- `shipments.sh` is the primary key; `pallets` reference it with `ON DELETE RESTRICT`. Shipments are never deleted.
- `shipment_refs`: `UNIQUE (sh, position)`; generated column `crn_unique` = `ref_value` when `ref_type = 'crn'`,
  else NULL, with `UNIQUE KEY uq_crn_new (crn_unique)`.
- `pallets`: `UNIQUE (sh, pallet_no)`, `code` unique.
- `scan_events.client_event_id` unique.
- **`history` is append-only**: database triggers refuse UPDATE and DELETE. Stored rows are in English; the
  interface renders them in the reader's language through the event registry (`app/core/history_text.php`).
- Settings are key/value rows in `settings` (`setting_key`, `setting_value`).

---

## 11. Analytics (licensed module `analytics`)

- `/reports`: shipment and pallet volumes, grouping by customer and carrier, operational status, period
  comparison, saved filters per user, CSV export.
- The licence check runs in the backend before any permission check; no role or override can reach the module
  without the licence. `reports.view` / `reports.export` are Admin-only by default.

---

## 12. Documents (PDF)

### 12.1 CMR
- A4 portrait, no margins, **text only** (the form is pre-printed), printed at **Actual size / 100%**.
- Field positions come from `app/data/cmr_field_positions_mm.csv` (setting `cmr_position_file`): x/y = top-left in
  mm, width, height, font size and alignment per field.
- Calibration (Page Setup › CMR): `x_final = x × scale_x + offset_x`, `y_final = 5 + (y − 5) × scale_y + offset_y`.
  A two-point calibration page (marks A and B with rulers) lets the user measure and enter the values.
- Number of copies: `cmr_copies` (1–4).
- Content: sender (boxes 1 and 22, from Company settings), consignee (2), place of delivery (3), place and date of
  taking over (4), "See details in attached Packing List" (5), summary ("This Order Contains: N Pallets",
  "Quantity: N Cartons"), references (+ PO for Amazon), goods (9), **gross weight in box 11**, net weight only when
  filled, instructions (13, first line + 3), carrier with its address (16), place and date of issue (21),
  "Name: / TruckNr.: / Date:" (23), and the SH number.
- SH number (2.7.2): Page Setup › "SH prefix pre-printed on the form" (`cmr_sh_preprinted_prefix`, 0–4 letters;
  missing = "NL" for installations from before 2.7.2). A number that starts with exactly that prefix is printed without
  it, beside the pre-printed letters; any other number is printed in full, 10.5 mm further left.
- Countries (2.7.2): every country (boxes 1, 2, 3, 4, 16, 22) is the full English name from the country table
  `app/data/countries.php` (`country_print_name()`); "NL", "Holanda" or "Netherlands" print as "The Netherlands".
  Box 4 is the sender country from Company settings. Text the table does not know is printed as stored.

### 12.2 Pallet labels
- 152 × 102 mm landscape, one page per pallet (1/N … N/N), for thermal label printers (e.g. Zebra ZP 450).
- Layout: logo + company + address; SH; SHIP TO with large name (shrinks to fit), city, country (full English name,
  2.7.2) and an ISO country box (code from the country table); PALLET "n / N"; references (or PO for Amazon); bottom line CARRIER · CTN – TOTAL SHIPMENT · WEIGHT / PALLET
  (AVG) · DATE dd-mm-yyyy; footer "Computer parts · Keep dry!" or the Amazon pallet-label notice; the pallet **QR
  code** (§6) with the readable code underneath. No text may be cut off.
- Page Setup › Label prints a sample (first and last label).

---

## 13. Languages and appearance

- Interface in English, Portuguese and Dutch (`lang/*.php`), chosen per user. Every key must exist in all three
  files (tested). Scripts read their texts from a per-page JSON catalogue (`#fn-i18n`).
- Countries are shown in the user's language from the ISO code on screens; documents keep the stored text.
- Theme per user: light, dark or automatic. Local fonts (Inter and others under `public/assets/fonts/`), inline SVG
  icons. Brand: "fnCtrl — Precision in Every Operation."

---

## 14. Licence

A licence is a JSON payload signed with Ed25519 (fnAdmin); the public keys are fixed in `app/core/product.php`.
It is bound to the installation code (`FNC-XXXX-XXXX-XXXX-XXXX`, shown on the Licence page) and to one or more
domains taken from the canonical base URL in `config.php`, never from the request's Host header alone.

- **Plans**: `cmr` (CMR only) and `cmr_labels` (CMR + labels).
- **Modules**: `dock` (loading control, requires `cmr_labels`), `verification` (online customer verification),
  `analytics` (reports).
- **User limit** per licence.
- **States**: no licence → 3-day trial with everything and 3 users, then read-only; valid licence → warning 30 days
  before expiry, 14 days of grace, then read-only.
- **Read-only**: viewing, searching, reprinting and exporting stay available; nothing new, no edits, no scanning.
  Nothing is ever deleted.
- The licence only removes permissions, for admins too. Menus, routes and buttons follow the active plan and
  modules.

---

## 15. Operations

- **Installer**: `bin/fncontrol-install.php` writes `config.php`, creates the schema and the first Admin. On first
  access, a four-step wizard (`?p=setup`: sender, reference format, place of issue + CMR printer, label printer)
  guides the Admin; it can be skipped.
- **Updates**: ZIP packages with a manifest signed with Ed25519, built by `bin/fncontrol-build-update.php` and
  signed by `bin/fncontrol-update-sign.php`. The Updates tab validates the signature, required PHP extensions and
  file hashes, enables maintenance mode, takes a backup and applies the files atomically.
- **Database tab**: pending migrations, backups before migrations, scheduled backups via CLI cron. Backups are
  encrypted with a public key (`.sql.gz.fncb`); the private key stays offline and is used with
  `bin/fncontrol-backup-decrypt.php`. Retention is configurable; the newest backups are always kept.
- **Integrity**: compares installed files with the release baseline. **System Health**: PHP version and
  extensions, database, crons, storage permissions, licence and keys.
- **Housekeeping** cron (`bin/fncontrol-housekeeping.php`, daily) applies the retention rules: login attempts after
  30 days, expired trusted devices, IP addresses in the history after 90 days.
  In 2.8.0 it also removes old API rate-limit rows, old webhook deliveries and expired password links;
  `--webhooks` only sends webhook deliveries that wait for a retry (suggested every 5 minutes when used).
- **E-mail** (2.8.0, General Settings › Email): SMTP through the company's own server (STARTTLS, SSL/TLS or none; AUTH
  PLAIN/LOGIN; password stored encrypted like the 2FA secrets; since 2.11.0 a user name needs STARTTLS or SSL/TLS, "none"
  is only for a relay without sign-in, and an older configuration with both is refused when sending and shown red in
  System health). Each feature is switched on separately: "Forgot
  password?" (one-time link, 30 minutes, at most 3 per user and 10 requests per IP address per hour, the answer never
  says whether the account exists; since 2.11.0 every request counts towards the IP limit, also for unknown names, and
  the e-mail is sent after the answer on PHP-FPM/LiteSpeed so the answer time does not reveal the account), invitation of new users (link valid 72 hours) and Email CMR (PDF with the full form,
  up to 5 addresses, optional blind copy to the sender, written in History). E-mail text is English.
- **Loading photos and proof of delivery** (2.9.0, both off by default): files in `storage/shipment-files/`
  (outside the web root). Since 2.11.0 loading photos are kept 365 days and proof-of-delivery records (name, signature,
  photos) 2 years; housekeeping removes the row first and the file after it, never during maintenance. The public POD
  page accepts at most 20 posts per IP address per hour (`429` after that), and the IP kept with a record is truncated
  like History IPs (IPv4 /24, IPv6 /64).
- **Integration API** (2.8.0, General Settings › API, `docs/API.md`): bearer tokens (SHA-256 stored, shown once,
  scopes `shipments:write` / `shipments:read`, expiry, revocation; since 2.11.0 a new token sees and cancels only its
  own orders unless created with `shipments:read-all`, older tokens unchanged), HTTPS only, 60 requests per minute per token,
  `Idempotency-Key` on create. API shipments wait in Incoming orders (`api_inbound`, status `awaiting_print`) until an
  operator prints them; the API only shows shipments that came in through it. Status changes go back by a signed
  webhook (HMAC-SHA256, retries for about a day, public HTTPS addresses only) or by polling `updated_since`.
- Privacy page (`privacy.php`) with the configured supervisory authority.

---

## 16. Not implemented (future work, not approved scope)

Listed only so that nobody assumes they exist: eCMR via a certified eFTI platform; visual label template editor
and drag-and-drop CMR position editor; label sizes and printer profiles; per-client settings panel and multi-tenant
SaaS base. Scope and priority are decided by Felipe in the project roadmap, not in this document.

## 17. Reference files

`app/data/cmr_field_positions_mm.csv` (calibrated CMR positions) and `docs/reference/` (blank CMR form). Customer,
carrier and real operational documents are never part of the repository.

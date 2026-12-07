# fnCtrl — architecture

Plain PHP 8.3+ (production 8.5), no framework, no Composer runtime, MariaDB, vanilla JavaScript. One installation per
company and database.

## Request flow

1. `public/index.php` (front controller) loads `app/core/bootstrap.php`: configuration, error handling, database,
   session (`__Host-fnc`), session limits, maintenance mode, licence state, language.
2. Unknown paths answer 404; a pending second factor goes to `login.php`.
3. **Every POST is checked for the CSRF token here, once** (`csrf_check()`), before any endpoint or view runs.
4. Endpoints that answer JSON, files or redirects are dispatched from tables in `app/core/endpoints.php`
   (`fn_endpoints()` before the page error handler, `fn_guarded_endpoints()` inside it). Each handler checks its own
   permission.
5. Pages come from the route table in `app/core/routes.php` (`fn_page_routes()`: route → view file and permission);
   `public/index.php` runs the files `fn_page_files()` returns (setup, POST action, view).
   The same table drives the navigation in `app/core/render.php`. Views in `app/views/` keep their own permission
   check as a second line.
6. Errors caught by the page handler are recorded (`error_report_record()`) and shown as a generic message.

Other entry points: `public/login.php`, `logout.php`, `privacy.php`, `image.php` (logos, public by design),
`health.php`, and command-line scripts in `bin/` (installer, updater, housekeeping, licence check).

## Layers

| Layer | Files | Rule |
|---|---|---|
| Entry points | `public/*.php`, `bin/*.php` | Parse the request, check access, call core functions, render. |
| Pages | `app/pages/<route>.php`, `app/actions/<route>.php`, `app/views/<route>.php` | A route can be split in three (ARC-02): the setup shared by GET and POST (loads data, checks the permission), the POST handler (calls core functions, then redirects or answers and always ends with `exit`) and the HTML view. `fn_page_files($route, $method)` (`app/core/routes.php`) returns the files to run: setup and action for POST, then the view. Variables the setup provides are declared in a docblock at the top of the action and view. 16 routes are split; the others are views only. |
| Core | `app/core/*.php` | Domain and infrastructure functions. Domain functions that change data check permissions with `domain_require()` (throws, never redirects), so they work from CLI and tests (ARC-01). |
| Data | MariaDB, `sql/schema.sql` + `sql/migrations/*.sql` | Migrations are additive and checksummed; `history` is append-only (triggers). |

Small shared helpers live in their own files so tests can load them alone: `locks.php` (named locks),
`authz.php` (`domain_require()`), `settings_values.php` (session limits, default goods), `routes.php`,
`endpoints.php`, `typed.php` (typed wrappers for PHP functions that return `false`/`null` on failure: `pdo_query()`,
`json_text()`, `preg_text()`, `date_text()`, `output_stream()`).

## Writes and locking

Shipment writes run through `shipment_write_locked()`: one transaction plus the named lock `cmr_shipment_write`
(10 s timeout; a timeout refuses the operation). `shipment_save()` returns `sh`, `customer_created` and
`correction_kind`; creation is idempotent per form token (`shipment_create_attempts`, claimed inside the same
transaction).

Named locks (`app/core/locks.php`) are server-wide in MariaDB, so names carry the schema: `<schema>.<name>`, or a
16-character hash of the schema when the full name would exceed 64 characters. While the newest change time (ctime) of
`VERSION` and `app/core/*.php` is under 24 hours old (`FN_LOCK_LEGACY_GRACE`), the old unscoped name is taken first as
well, so processes of the previous version and of this one exclude each other during an update. The window follows
the files, so an upgrade, a rollback and a re-upgrade each open it again; no database row is involved. Only locks actually obtained are released.

## Decisions recorded

- **No framework** for now; clean up gradually (owner decision, 2026-12-04).
- **History identities** stay login strings (DB-03); a deleted user's login stays reserved. No `user_id` migration.
- **No history retention** (DB-02): `history` is append-only and the application never deletes it. A retention
  period would need a migration that replaces the `history_no_delete` trigger and an owner decision on which events
  may expire.
- **`app_secret` stays in the database** (SEC-05); **`image.php` stays public** (SEC-06). See
  `release/production/SECURITY.md`.
- **Database column guards** (`db_column_exists()` for columns of migrations 019–022 and 027) stay: an update copies
  files before migrations run, and administrators may use the site during maintenance, so new code can briefly run
  against the old schema (DC-08).
- **Unreferenced public assets** (`favicon-16/32/48.png`, `assets/img/favicon.svg`, brand SVGs) stay: they may be used
  by the website, fnAdmin or e-mails, which are outside this repository (DC-09).
- CMR and labels are always printed in English.

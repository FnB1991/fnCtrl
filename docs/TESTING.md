# fnCtrl — testing

## Entry point

    php bin/run-tests.php

1. PHP lint of every tracked PHP file.
2. Every `tests/*.php` file in its own PHP process. A test passes when it exits with 0 and prints no line that starts
   with `FAIL`, `PHP Fatal` or `Fatal`. A failing test is run once more before it counts as failed.
3. PHPStan (level 10, `phpstan.neon`) and Pest when installed (`composer install`). `FN_REQUIRE_TOOLS=phpstan` (CI)
   turns a missing analyser into a failure.

Run one test: `php tests/<name>_test.php`.

## Kinds of tests

| Kind | Where | What it can show |
|---|---|---|
| Unit / behaviour, in process | most `tests/*_test.php` | Core functions against SQLite doubles or recording PDO doubles. |
| Front controller, over HTTP | `tests/front_controller_behaviour_test.php`, harness `tests/_harness.php`, router `tests/support/probe_router.php` | Runs the real `public/index.php` under PHP's built-in server. The scenario (user, permissions, stubbed return values) travels in an `X-Fn-Probe` header; domain functions are recorded, not run. Routing, 404s, route permissions, the central CSRF check and every endpoint. |
| Real MariaDB | `tests/mariadb_integration_test.php`, worker `tests/support/mariadb_worker.php` | Installs a throw-away database with the real schema and migrations, then uses one process per connection: named-lock exclusion across connections and schemas, the rolling-update lock window, create / correct / idempotency / scanning / loading / revert / batch / cancel, rollback, append-only history, migration idempotency. **SQLite doubles are not evidence for locking; this test is.** |
| Static resources | `tests/static_resources_test.php` | Every literal translation key exists; en/pt/nl have the same keys and placeholders; every literal CSS class is styled or a listed hook. |
| Source text | older files (`alpha*`, `pl*`, `v12x`–`v25x`) | Check that a piece of code is present, through `tests/_source_match.php`: `src_has()`, `src_pos()`, `src_count()`, `src_function()`, `src_code_regex()` and `src_file()` compare code with whitespace, brace and quote layout normalised, so formatting does not break them; `src_file('app/views/X.php')` reads the page setup, action and view of a split route together. Negative checks (code must be absent) stay exact. New tests should check behaviour instead. |
| Browser | `tests/*.py` listed in `tests/browser-tests.txt` | Chromium (Playwright for Python) against views rendered from PHP fixtures. CI job `browser`. |

### MariaDB test

Skipped unless these are set; the user needs `CREATE`/`DROP` on databases named `fnit_%`:

    FN_TEST_MARIADB_HOST=127.0.0.1 FN_TEST_MARIADB_PORT=3306 \
    FN_TEST_MARIADB_USER=fntest FN_TEST_MARIADB_PASS=... php tests/mariadb_integration_test.php

`FN_REQUIRE_TOOLS=...,mariadb` makes a missing configuration a failure (CI does this; the `test` job starts a
MariaDB 11.8 service). The test copies `app/`, `sql/`, `lang/`, `data/` and `VERSION` to a temporary folder, so the
installation never writes into the working tree, and drops its databases at the end.

`tests/v2100_data_integrity_mariadb_test.php` (2.10.0) uses the same switches: backup format 2 and restore into an
empty database, a format-1 dump from the 2.9.3 writer (`tests/fixtures/backup_v293_writer.php`) failing the
documented way and restored by the tool, the files archive, faults during backup and photo storage
(`fn_test_fault()`, active only under `FNCONTROL_TEST_BOOTSTRAP`), six concurrent proof-of-delivery submissions, and
the orphan quarantine.

`tests/v2101_operations_mariadb_test.php` (2.10.1) uses the same switches and runs the real command-line tools of a
private copy: cron behaviour in normal mode, during maintenance (flag file and setting) and without `config.php`
(exit codes 0/2/3/4), the free-space check of the files archive (through `$GLOBALS['FN_TEST_DISK_FREE']`, read only
under `FNCONTROL_TEST_BOOTSTRAP`, also via `php -d auto_prepend_file`), format-1 and format-2 restores across batch
boundaries, a failed restore with and without `--cleanup`, and the quarantine recovery snippet of `ROLLBACK.md` run as
written. Without a database: `tests/v2101_backup_health_test.php` (System health backup lines on fixture folders),
`tests/v2101_backup_retention_test.php` (14-day files archive retention), `tests/v2101_get_no_write_test.php` (no
database write on GET, through the real front controller), `tests/v2101_user_agent_test.php`,
`tests/v2101_doc_versions_test.php`.

`tests/v2110_api_mariadb_test.php` (2.11.0) uses the same switches: six parallel webhook workers (40 deliveries, each
sent once), a worker that stops after its claim (fault point `webhook_claimed`) and the expiry of the claim, API order
isolation between tokens (read, list, CMR PDF, cancel; legacy and `shipments:read-all` tokens), the order list
(golden comparison with the single-order view and a statement count), webhook settings with private addresses and
`X-Forwarded-Proto` from trusted and untrusted addresses. `tests/v2110_security_mariadb_test.php`: password-reset
timing against a slow local SMTP server (`$GLOBALS['FN_TEST_AFTER_RESPONSE']`) and the per-IP limit, proof-of-delivery
IP truncation and rate limit (also through `public/pod.php`), loading-photo retention (deletion order through the fault
point `shipment_file_unlink`, missing files, filesystem errors, crafted paths and links, maintenance) and the licence
offline e-mails. Without a database: `tests/v2110_webhook_ssrf_test.php` (every refused range, DNS rebinding stub
through `$GLOBALS['FN_TEST_WEBHOOK_RESOLVE']`, a local HTTPS receiver with its own certificate authority on the cURL and
the stream path), `tests/v2110_mail_auth_test.php` (SMTP AUTH only after STARTTLS, against the fake server in STARTTLS
mode) and `tests/client_ip_test.php` (CIDR ranges).

`tests/v2113_scan_group_mariadb_test.php` (2.11.3) uses the same switches: migration 032 on a fresh installation and
on a 2.11.2 schema with existing scan records (the old column reproduces error 1406; rows, indexes and the unique
client id are unchanged after the upgrade), combined sessions of 2, 3, 10 and 30 shipments (every scan recorded with
the full SH list, duplicate and replay answers, all-or-nothing confirmation, one shared `loading_event_id`, one
`Loaded` event per shipment, a second confirmation refused) and a 31-shipment group refused by scan, reset and
confirmation before anything is written. Without a database: `tests/v2113_scan_errors_test.php` (scan error
classification in `loading-scan.js` and the endpoints, the single group-size limit, language keys).

`tests/v2120_loading_workflow_test.php` (2.12.0, no database) runs `tests/js/loading_workflow_runtime.js` in Node: the
Outbound loading state machine (row states, bar modes Start / Continue / Confirm, no partial group, 30/31 limit, pallet
totals) and the combined scan page against a fake page (messages naming the shipment, per-shipment progress, locked
confirmation, one confirmation request with "Saving…", a shipment no longer pending blocks the page). It also checks
EN/PT/NL parity and placeholders of the workflow texts and pins the markup, CSS and server pieces.

`tests/v2111_ui_remediation_test.php` (2.11.1, no database) pins the UI remediation markup (UI-01 to UI-29) and the
service worker cache name; `tests/v2111_ui_remediation_browser_test.py` checks the layouts at 1920 to 375 px.

### Browser tests locally

    pip install playwright==1.48.0
    CHROMIUM_PATH=/path/to/chrome python tests/<name>.py

## Formatting (CQ-01)

The tree is formatted: PHP with PHP-CS-Fixer (`.php-cs-fixer.dist.php`, PSR-12, non-risky rules), the project's own
JavaScript and JSON with Prettier 3.8.1 (`.prettierrc.json`, `.prettierignore`). CSS is excluded on purpose: its
byte layout is pinned by the theme fixtures (`tests/v170_dm1_*`, `tests/v170_dm2_*`). The CI job `format` is
**blocking**.

    php php-cs-fixer.phar check --diff --using-cache=no     # or vendor/bin/php-cs-fixer
    npx prettier@3.8.1 --check .

Use `--using-cache=no` locally: a stale cache can hide unformatted files. The one-off formatting commit is listed in
`.git-blame-ignore-revs` (`git config blame.ignoreRevsFile .git-blame-ignore-revs`).

After a change to `public/assets/app.css`, run `php tests/tools/regenerate_theme_reference.php .`: it rewrites
`tests/fixtures/theme_gallery_reference.css` and prints the two SHA-256 pins to put in the DM-1/DM-2 tests. Review the
CSS diff first; the pins only prove the fixture matches the stylesheet.

## Static analysis

PHPStan **level 10** (max) is clean (`phpstan.neon`; `app/`, `public/`, `bin/`, including `app/pages` and `app/actions`).
Functions that can return `false`/`null` are called through typed wrappers in `app/core/typed.php` or checked
explicitly. Level 9 reports about 2,200 findings (`mixed` from request and database arrays) and is not planned.

Semgrep (CI job `semgrep`, blocking): `p/php`, `p/javascript` and `.semgrep/fnctrl.yml`. Test the project rules with
`cd .semgrep && semgrep --test --metrics=off .`. Exclusions and their reasons: `release/production/SECURITY.md`.

## CI jobs (`.github/workflows/ci.yml`)

| Job | Blocking | What it runs |
|---|---|---|
| `test` (PHP 8.3, 8.5) | yes | Lint, every `tests/*.php`, PHPStan level 10, the MariaDB 11.8 integration test (service container; `FN_REQUIRE_TOOLS=phpstan,mariadb`), third-party file hashes (`bin/fncontrol-third-party.php`), release archive validation (`git archive` from tracked files, `unzip -t`, no config/secrets/backups inside) |
| `browser` | yes | The Python Playwright tests in `tests/browser-tests.txt` (layout at phone/tablet/desktop widths, menus, search; WCAG AA contrast, field borders and focus outline in light and dark themes, `v126pl3_accessibility_browser_test.py`). The full theme token sets are checked by `tests/v170_dm1_*`/`v170_dm2_*` |
| `format` | yes | PHP-CS-Fixer and Prettier in check mode |
| `semgrep` | yes | Semgrep with the configs above |
| `secrets` | yes | gitleaks 8.30.0 (SHA-256 pinned), working tree and full history |

Not in CI (done by hand for a release and reported in the release review): full-page screenshots of every page at
390/768/1280 px in light and dark with an axe-core WCAG 2.2 A/AA scan, and the signed upgrade/rollback paths with a
test key.

## Development helpers

- `php tests/tools/unused_lang_keys.php` lists translation keys no code refers to (review each with grep before
  removing it from all three language files).

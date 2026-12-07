# fnCtrl — testing

## Entry point

    php bin/run-tests.php

1. PHP lint of every tracked PHP file.
2. Every `tests/*.php` file in its own PHP process. A test passes when it exits with 0 and prints no line that starts
   with `FAIL`, `PHP Fatal` or `Fatal`. A failing test is run once more before it counts as failed.
3. PHPStan (level 6, `phpstan.neon`) and Pest when installed (`composer install`). `FN_REQUIRE_TOOLS=phpstan` (CI)
   turns a missing analyser into a failure.

Run one test: `php tests/<name>_test.php`.

## Kinds of tests

| Kind | Where | What it can show |
|---|---|---|
| Unit / behaviour, in process | most `tests/*_test.php` | Core functions against SQLite doubles or recording PDO doubles. |
| Front controller, over HTTP | `tests/front_controller_behaviour_test.php`, harness `tests/_harness.php`, router `tests/support/probe_router.php` | Runs the real `public/index.php` under PHP's built-in server. The scenario (user, permissions, stubbed return values) travels in an `X-Fn-Probe` header; domain functions are recorded, not run. Routing, 404s, route permissions, the central CSRF check and every endpoint. |
| Real MariaDB | `tests/mariadb_integration_test.php`, worker `tests/support/mariadb_worker.php` | Installs a throw-away database with the real schema and migrations, then uses one process per connection: named-lock exclusion across connections and schemas, the rolling-update lock window, create / correct / idempotency / scanning / loading / revert / batch / cancel, rollback, append-only history, migration idempotency. **SQLite doubles are not evidence for locking; this test is.** |
| Static resources | `tests/static_resources_test.php` | Every literal translation key exists; en/pt/nl have the same keys and placeholders; every literal CSS class is styled or a listed hook. |
| Source text | ~76 older files (`alpha*`, `pl*`, `v12x`–`v25x`) | Check that a piece of code is present. They break when code is reformatted (see "Formatting"). New tests should check behaviour instead. |
| Browser | `tests/*.py` listed in `tests/browser-tests.txt` | Chromium (Playwright for Python) against views rendered from PHP fixtures. CI job `browser`. |

### MariaDB test

Skipped unless these are set; the user needs `CREATE`/`DROP` on databases named `fnit_%`:

    FN_TEST_MARIADB_HOST=127.0.0.1 FN_TEST_MARIADB_PORT=3306 \
    FN_TEST_MARIADB_USER=fntest FN_TEST_MARIADB_PASS=... php tests/mariadb_integration_test.php

`FN_REQUIRE_TOOLS=...,mariadb` makes a missing configuration a failure (CI does this; the `test` job starts a
MariaDB 11.8 service). The test copies `app/`, `sql/`, `lang/`, `data/` and `VERSION` to a temporary folder, so the
installation never writes into the working tree, and drops its databases at the end.

### Browser tests locally

    pip install playwright==1.48.0
    CHROMIUM_PATH=/path/to/chrome python tests/<name>.py

## Formatting (CQ-01)

`.php-cs-fixer.dist.php` (PSR-12, non-risky rules only), `.prettierrc.json` / `.prettierignore` (JS and CSS in
`public/assets`) and `.editorconfig` describe the target layout. CI job `format` runs both in check mode and is
**report only** (`continue-on-error`).

The tree is not formatted yet. Measured on 2026-12-07: PSR-12 formatting changes 262 PHP files and makes 76 test files
fail (307 failing checks); Prettier on the 14 asset files makes 45 test files fail. These are the source-text tests
above. Order of work: convert those tests to behaviour checks (or let them compare whitespace-normalised code), then
format the tree in one commit that changes nothing else, then remove `continue-on-error` from the `format` job.

    composer install && vendor/bin/php-cs-fixer check --diff     # report
    npx prettier@3.8.1 --check .                                  # report

## Static analysis

PHPStan level 6 is clean. Level 7 reports 128 findings on 2.6.0 (mostly `PDO::query()` results used without a
`false` check, `method.nonObject` 45, `argument.type` 41); raise one level per change, as before.

Semgrep (`p/php`, `p/javascript`) runs in CI as an informational job.

## Development helpers

- `php tests/tools/unused_lang_keys.php` lists translation keys no code refers to (review each with grep before
  removing it from all three language files).

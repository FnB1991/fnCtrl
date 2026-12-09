# fnCtrl

Warehouse Dispatch Documentation & Loading Control: CMR, pallet labels, loading dock, lookup and history.
*Precision in Every Operation.* Private repository, proprietary code.

Before working on this code, read `docs/SPEC.md` (the product specification: numbering rules, permissions,
the `/scan` flow, PDF layouts, appearance) and `docs/RELEASE_PROCESS.md` (how a release is validated before
production). `CHANGELOG.md` has the technical history; `app/data/changelog.php` is the separate, user-facing
"What's new" shown inside the app itself — update both on every release, they do not stay in sync automatically.

## Branches and workflow

- `main` is the current baseline; `VERSION` holds the version actually shipped. The repository's real git
  history starts from a single "Baseline rev5" import commit that brought in the full pre-1.6.0 codebase in one
  shot — versions before that have no per-feature commit history.
- In practice, two workflows coexist:
  - **Small, low-risk fixes** (a parsing bug, a UI spacing issue) are committed straight to `main`, validated by
    the automated test suite only.
  - **Larger or riskier changes** (the kind that touch the database, licensing, or security-relevant code) go
    through a feature branch, independent review, and a staging pass against a real MariaDB instance before
    merging to `main` — see `docs/RELEASE_PROCESS.md` for the full process, and
    `docs/incident-2026-11-23-remediation.md` for an example of it followed end to end.
- Pushing directly to `main` from an automated/agent session is blocked by design; such changes go through a
  branch and a pull request for a human to merge.

## What is not in the repository

`config.php`, keys, `.env` files, database dumps and runtime data under `storage/`
(update backups, staging, history, secrets, verification, migration error state) are excluded by `.gitignore`.
The empty `storage/` folders are kept with `.gitkeep`.

## Tests

    php bin/run-tests.php

Runs the PHP lint, the PHP test suite and PHPStan when it is installed (`composer install`). Most tests use SQLite
doubles; `tests/mariadb_integration_test.php` runs against a real MariaDB when `FN_TEST_MARIADB_*` is set (CI starts a
MariaDB service and requires it). CI (`.github/workflows/ci.yml`) also checks the bundled third-party hashes
(`bin/fncontrol-third-party.php`), runs the Chromium browser tests listed in `tests/browser-tests.txt`, and fails on PSR-12 (php-cs-fixer) or Prettier
layout differences, PHPStan level 10 findings and Semgrep findings. Details: `docs/TESTING.md`.
Architecture and recorded decisions: `docs/ARCHITECTURE.md`.

This repository does not authorize any release or deployment. Production is never touched from here.

# FNCTRL (fnControl)

Warehouse Dispatch Documentation & Loading Control: CMR, pallet labels, loading dock, lookup and history.
*Precision in Every Operation.* Private repository, proprietary code.

Before working on this code, read `CLAUDE.md` (operational instructions, FNCTRL Development Framework 3.0).
For history and reference only, `FNCTRL_ENGINEERING_DECISIONS.md` and `FNCTRL_DECISION_LOG.md`.
The previous `FNCTRL_PROJECT_CONTEXT.md` was removed in the transition to Framework 3.0; its last version is in commit `8246bee`.

## Branches

- `main`: the approved baseline. The first commit is the rev5 working copy
  (`fnctrl_working_copy_sim79_rev5.zip`, sha256 `c566a619b32d36c588360d1adc32de5d5451e1824de0aded294c699d5b032050`),
  production version 1.6.0. Only approved work is merged here.
- `integration/*`: consolidated work under review. Each one is opened as a pull request against `main`
  and is not merged until the Product Owner approves it after independent review.

## What is not in the repository

`config.php`, keys, `.env` files, database dumps and runtime data under `storage/`
(update backups, staging, history, secrets, verification, migration error state) are excluded by `.gitignore`.
The empty `storage/` folders are kept with `.gitkeep`.

## Tests

    php bin/run-tests.php

This repository does not authorize any release or deployment. Production is never touched from here.

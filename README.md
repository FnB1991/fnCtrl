# FNCTRL (fnControl)

Warehouse Dispatch Documentation & Loading Control: CMR, pallet labels, loading dock, lookup and history.
*Precision in Every Operation.* Private repository, proprietary code.

Before working on this code, read `CLAUDE.md` first. It contains the
operational engineering rules and workflow.

Read the other project documents only when the task needs them:
- `FNCTRL_PROJECT_CONTEXT.md`: architecture, current system facts and known divergences.
- `FNCTRL_ENGINEERING_DECISIONS.md`: pending decisions, frozen areas and current authorization status.
- `FNCTRL_DECISION_LOG.md`: verify whether a decision was formally approved.

Do not repeatedly load all context documents for a small, localized task.
Never infer approval from a recommendation, code comment or historical note.

## Browser debugging

For UI and runtime tasks, Claude Code should use Claude in Chrome when the
user has connected it. This allows it to reproduce problems in the running
application, inspect browser errors and verify fixes in the actual interface.
The user enables the integration with `/chrome`; project settings must not
force browser access.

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

    composer test

This repository does not authorize any release or deployment. Production is never touched from here.

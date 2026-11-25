# Incident 2026-11-25 — shipment-creation idempotency (duplicate shipments)

This documents the duplicate-shipment defect found in production, the root cause, the fix, and the staging
validation done against a real MariaDB instance before the fix is considered ready to merge. It is a separate
incident from `docs/incident-2026-11-23-remediation.md` (SH numbering / pallet-scan / batch-loading), which this
document does not revisit.

## 1. The incident

Two near-simultaneous requests, both submitting the main "new shipment" form with the identical client-side
create-token (a double-click, or a browser re-sending the same POST after a dropped connection), created **two
real shipments** in production — `NL2611M0002` and `NL2611M0003` — from what the user experienced as one
submission. `shipment_create_attempts` (the idempotency ledger table that already existed at this point, from an
earlier pass on this same branch) recorded only **one** completed row, confirming the duplicate was not a
visible-to-the-user double-click the operator caused by re-clicking after seeing an error — the server itself let
a second, distinct shipment through for an attempt it had already completed once.

## 2. Root cause

`app/views/new.php`'s POST handler, at the time of the incident, called
`unset($_SESSION['_shipment_create_tokens'][$sessionToken])` immediately after `save_shipment()` returned — the
idea being that a "consumed" token should force any resubmission to mint a fresh one.

PHP's default session handler serializes requests that share a session: it holds an exclusive file lock on the
session data for the whole request, so two requests from the same browser tab do not actually race on `$_SESSION`
at all — they run strictly one after another, never concurrently. The **first** request to run reached the
`unset()` line, removed its own token, and released the session lock on completion. By the time the **second**
request (carrying the identical, already-used token) ran its own token-presence check, the token was already gone
— `$sessionToken` resolved to `null`, and `save_shipment()` was called with **no** token at all. `save_shipment()`
treats a missing token exactly like a caller that never sends one (a deliberate, separate code path for callers
that don't want idempotency protection) and lets the request through unconditionally — bypassing the DB-level
`UNIQUE KEY` claim/replay guard entirely. The DB-level guard itself (`shipment_claim_attempt_in_transaction()`,
inside the same `GET_LOCK("cmr_shipment_write")` + transaction as the shipment insert) was never at fault; it is
only as strong as the guarantee that two retries of "the same attempt" actually carry the same token, and the
session-mutation above silently broke that guarantee for the second of any two near-simultaneous requests.

## 3. The fix

Branch `release/1.7.3-sync`, commits (chronological):

| Commit | Change |
|---|---|
| `67b1aca` | First pass: double-submission guard added to the main creation form (idempotency token, `shipment_create_attempts` table, migration 023) |
| `d89aa50` | Self-audit of `67b1aca` found and closed further atomicity/security gaps (see commit message for M-1/C-1 labels referenced in `new.php`'s inline comments) |
| `7bfa2ef` | Fixed `shipment_create_attempts.sh` column type/collation to match `shipments.sh` exactly (found necessary once run against real MariaDB — see §4) |
| `c334de5` | Trust any syntactically valid create-token without an additional session-presence gate (the session check added no security value beyond `csrf_check()`, and was actively harmful — see next row) |
| `83c745f` | **The actual fix**: stop removing the token from `$_SESSION` after first use. The session-ownership check is kept (it proves provenance — this token was actually issued to this session — which `csrf_check()` plus this check together use to reject a forged/foreign-session token), but it is no longer what makes creation idempotent. Idempotency is enforced exactly once, atomically, by the `UNIQUE KEY` on `shipment_create_attempts.token`. |
| `265d8cf`, `48068c8` | Two bugs found and fixed in the regression test's own real-MariaDB (MDB-1) scenario — not in application code — during the staging validation described below (see §4) |

No change to SH numbering, reference modes, or any existing validation rule. Classified in `CHANGELOG.md` as a
data-integrity fix (double-submission prevention), not a security fix — no unauthorized access or privilege
change is involved, only enforcement of "one submission, one shipment."

## 4. Staging validation against real MariaDB (2026-11-25)

The automated suite (`tests/v180_token_consumption_regression_test.php`, 15 checks) runs against an in-memory
SQLite shim for most of its scenarios — sufficient for the single-process logic (session-ownership check present,
destructive `unset()` gone, cross-session token rejection, pre-commit failure cleanup, retries) but **not**
sufficient to prove the concurrency claim itself: SQLite is single-writer and the shim's own comments document
that its `GET_LOCK`/`RELEASE_LOCK` are no-ops. A dedicated scenario in the same file (MDB-1) self-skips unless a
real `config.php` is present, specifically to force this validation onto a real database before any verdict is
given.

Setup: `fnctrl-staging` (Multipass VM, Ubuntu 24.04, MariaDB 11.8, database `fncontrol_staging` — separate from
the `cloudpanel` production VM), code at commit `48068c8`.

**Test — two independent connections racing the same create-token.** Two independent PHP CLI processes
(`proc_open`), each opening its own MariaDB connection via the application's real `db()`/config bootstrap, each
calling the real `save_shipment()` with the identical create-token and different CRNs:

```
MDB-1 worker A: PID:39128:CONN:161   SH:NL2611-0013
MDB-1 worker B: PID:39127:CONN:160   SH:NL2611-0013
```

- Different MariaDB connection IDs (161 vs 160) confirm genuinely independent connections, not one process or a
  reused connection.
- Both workers resolved to the **same** shipment number — the second call correctly replayed the first result
  rather than creating a second shipment.
- Independent SQL (run separately from the test's own assertions) confirmed exactly one row in `shipments` and
  exactly one `done` row in `shipment_create_attempts` for the shared token.
- A third, sequential retry with the same already-completed token produced no duplicate (`TOTAL SHIPMENTS ... NOW:
  1`), and `history` held exactly 2 rows from the single successful creation (`Customer created`, `CMR created`)
  — confirming no duplicate side effects beyond the shipment row itself.

**Two test-harness bugs found and fixed during this run** (both in the test file, not in application code — both
only surfaced the first time this scenario ran against a real `config.php`/MariaDB environment, which a sandbox
with no `config.php` cannot reproduce):

1. The worker subprocess required `config.php` without assigning its returned array to
   `$GLOBALS['CONFIG']` (which the real app bootstrap does separately), so `db()` inside each worker built its PDO
   connection from null config values and threw before printing anything. Fixed in `265d8cf`.
2. The worker's synthetic actor was `role=>'admin'` with a login (`regression-test`) that doesn't exist in any
   real `users` table; `resolve_shipment_responsible()` only does an active-user DB lookup for an admin actor, so
   this threw `err_responsible_invalid` against real MariaDB before ever reaching the idempotency logic under
   test. Fixed in `48068c8` by using a non-admin actor, matching this file's own default actor for every other
   scenario.
3. (`7bfa2ef`, found in the same pass) Migration 023's `sh` column was originally `VARCHAR(40)` with no explicit
   collation, which picked up MariaDB 11.8's new default collation (`utf8mb4_uca1400_ai_ci`) instead of
   `shipments.sh`'s `utf8mb4_unicode_ci` — InnoDB refused the foreign key with errno 150. SQLite enforces neither
   column width nor collation on a foreign key, so the automated suite never caught this; fixed by matching
   `shipments.sh` exactly (`VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci`).

Full local suite after all fixes: `lint: 230/230 ok`, `tests: 144/144 ok`.

Test data (`MDB1 Regression BV`, shipment `NL2611-0013`) removed from staging after validation — `shipments`,
`shipment_create_attempts`, `shipment_refs`, `pallets` rows deleted; the 2 `history` rows were **not** deleted
(the table's `history_no_delete` trigger correctly refused it — append-only by design — and was not worked
around).

## 5. Verdict

**FIX VERIFIED.** Two independent MariaDB connections issuing the same create-token concurrently produced exactly
one shipment and exactly one idempotency ledger record; a subsequent retry produced no duplicate; the full
regression suite passes. Not merged to `main`, not tagged, not deployed as part of this validation — see PR #3.

## 6. Open items (not part of this incident, tracked separately)

- PR #3's title/description predates these commits and undersells the scope of what it now contains (a feature,
  a migration, and this fix) — see the PR review for the recommended correction before merge.
- This validation ran the regression test as the `ubuntu` CLI user over SSH on `fnctrl-staging`, not through
  PHP-FPM under the site-specific user production actually uses (per `release/production/INSTALL.md`'s
  CloudPanel model) — file-permission-dependent paths were not exercised under that exact production user model.
- fnAdmin's own signed-update mechanism (signature verification, package hashes, per-customer version tracking)
  is outside this repository and was not inspected as part of this incident; confirm separately before tagging.

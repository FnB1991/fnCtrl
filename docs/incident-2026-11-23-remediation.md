# Incident 2026-11-23 — remediation record

This documents the work done on branch `remediation/incident-2026-11-23` after the 2026-11-23 incident, and the
staging validation done against a real MariaDB instance before this branch is considered ready to merge.

## 1. Fixes delivered on this branch

| # | Issue | Fix | Commit |
|---|---|---|---|
| 1 | SH numbering could be derived incorrectly from references | Corrected the reference-derived SH numbering logic | `3e9dcef` |
| 2 | Pallet-scan manual entry accepted a bare number with zero code verification, bypassing the QR/token check entirely | Removed the bare-number manual-entry shortcut; manual entry now requires the full pallet code, validated the same way a camera scan is | `3e9dcef` |
| 3a | No way to confirm loading for several shipments on one truck at once | Added `mark_loaded_batch()` and a batch-confirm UI ("Camada 1") | `859ebf4` |
| 3b | No way to scan pallets of several shipments in one continuous session | Added combined multi-shipment scan session — `pallet_scan_*_group()` functions, dispatch in `loading-scan-api`/`loading-scan-reset`, grouped view/JS ("Camada 2") | `e54bf11` |

All three ship with behavioural + structural automated tests. Full suite: **2005/2005 passing** (SQLite-backed —
see section 2 for what that does and doesn't prove).

## 2. Staging validation against real MariaDB (2026-11-24)

The automated suite above runs against an in-memory SQLite harness that translates MariaDB-only syntax
(`UTC_TIMESTAMP()`, `FOR UPDATE`, `GET_LOCK()`). SQLite is single-writer, so it cannot exercise real row locking,
named locks, or collation — exactly the properties that matter for a warehouse with several operators scanning at
once. This section records a separate validation pass against a real MariaDB 11.8 instance (the same version as
production), on an isolated staging VM (`fnctrl-staging`, separate from the `cloudpanel` production VM and from
any other MariaDB server — named locks are server-wide, so an isolated instance was required to test them safely).

Setup: MariaDB 11.8.10 installed from the official repo, database `fncontrol_staging` created via
`bin/fncontrol-install.php` (23/23 migrations applied) against the exact code at commit `e54bf11`.

### Test A — concurrent scan of the same pallet

Five processes raced to scan the exact same pallet code (`ZCONCA-P01`) simultaneously, each retrying on any
non-`ScanRequestException` error (mirroring the real API: a 503 is retried by the client JS, a 422 is not).

- One process won (`result=ok`); the other four hit `SQLSTATE HY000 1020 "Record has changed since last read"` on
  their first attempt, then correctly resolved to `result=duplicate` on retry.
- Final state: exactly one `ok` and four `duplicate` rows in `scan_events` for that pallet; the pallet was marked
  scanned exactly once.
- **Finding:** error 1020 comes from `innodb_snapshot_isolation`, a setting that defaults to `ON` since MariaDB
  11.6.2. It did not exist in any version this codebase was previously tested against, and SQLite cannot produce
  it. The application's existing transient-error handling (generic `Throwable` → 503 + `Retry-After: 3`, retried
  automatically by `loading-scan.js`) already absorbs it correctly with no scan lost or duplicated. No code change
  was needed — this confirms the existing design is correct for a MariaDB version newer than the one in mind when
  it was written.

### Test B — group-scan lock-ordering stress (Camada 2)

Two processes called `pallet_scan_record_group()` against the same two shipments, in opposite input order, 300
times each (600 total), to try to trigger a deadlock from the multi-row `SELECT ... WHERE sh IN (...) FOR UPDATE`.

- **0 errors out of 600.** The `sort($shList)` inside `pallet_scan_record_group()` (which guarantees both
  processes lock shipment rows in the same real order regardless of the order they were given) holds under real
  MariaDB concurrency, not just by inspection.

### Test C — `GET_LOCK("cmr_shipment_write")` stress

Eight processes raced for the named lock that serializes shipment create/edit/cancel across the app, each holding
it 400ms.

- Perfect serialization: every ACQUIRE/RELEASE window was disjoint, no process failed to acquire the lock (10s
  timeout never hit), total wall time (~3.47s) matched 8 × 0.4s. Confirms the lock that `save_shipment()` relies on
  to prevent concurrent shipment writes behaves correctly under real contention.

### Test D — collation of `pallets.code`

`pallets.code` is `utf8mb4_unicode_ci` (case-insensitive) in the real schema. Confirmed that a lookup with
different casing still matches the stored row, and that the `UNIQUE KEY` correctly rejects a differently-cased
duplicate rather than silently creating a second row. The application already uppercases every code before any DB
call (`pallet_scan_parse()`), so this was a non-issue in practice — now proven against the real schema instead of
assumed.

### Verdict

The staging-MariaDB-validation condition from the original audit is **closed**. All four concurrency-sensitive
mechanisms this branch touches or depends on (row locking, group-lock ordering, named-lock serialization,
collation) were exercised against the real engine and version, not just simulated.

## 3. Deploy-readiness: production base mismatch and fix (2026-11-24)

Before building the 1.7.0 → 1.7.1 update package, fnAdmin's dashboard reported production (`cmr.fnsolutions.online`)
as running `1.7.0`. Building the package straight from the commit that carries `VERSION=1.7.0` in this repo
(`f2b3530`) produced a package that production's own `update_check_base()` (A-03) correctly rejected:
`app/core/system_updates.php` did not match the declared base hash.

**Root cause:** two commits on 2026-11-23, two minutes apart, both carry `VERSION=1.7.0`:

- `52b1f51` — "Update base covers the whole release tree, not only the replaced files"
- `f2b3530` — "Update engine 2.0: verify installed files against package base hashes; release 1.7.0"

`52b1f51` is the one that was actually built, signed and applied — confirmed on 2026-11-24 by SHA-256 of two files
read directly off production (`app/core/system_updates.php`, `lang/en.php`), both matching `52b1f51` exactly and
neither matching `f2b3530`. There was no code drift or manual hotfix in production; the ambiguity was entirely
in the repo — `VERSION` was bumped before the release commit for that version was finalised, so "1.7.0" named two
different trees.

**Fix shipped on this branch:**

1. `bin/fncontrol-build-update.php` now records the exact git commit(s) a package was built from — a `source`
   object in `manifest.json` (`base_commit`, `release_commit`), informational only, read by nothing in the apply
   path. A future base mismatch can be traced to the exact commits without re-deriving them from file hashes by
   hand. It also warns on stderr if either tree has uncommitted changes when built. Covered by
   `tests/v170_update_builder_test.php` (`builder_records_base_commit`, `builder_records_release_commit`).
2. Annotated git tags `v1.7.0` (→ `52b1f51`, the commit actually running in production) and `v1.7.1` (→ this
   branch's merge commit) were added and pushed, so "the Nth release" is a fixed point in history from now on.
3. Practice going forward: bump `VERSION` only on the commit intended to be built and signed — not earlier in the
   same work. When in doubt about what a running instance is actually built from, fnAdmin's dashboard version
   string is self-reported by the app and only as reliable as `VERSION`; the hash-comparison method in this
   section is the fallback of record.

The corrected package (base `52b1f51`, release this branch's HEAD) was rebuilt and handed to Felipe to sign in
fnAdmin.

## 4. Post-release review fixes (2026-11-24)

After 1.7.1 was live, Felipe did a full functional/design pass on production and reported four issues, fixed as
follows:

1. **Loading page ("Camada 1") layout shift.** Checking the first shipment row revealed the batch-action bar
   (`#loading-batch-bar`), which was previously toggled with the `hidden` attribute — this changed the row's
   `display`, so every row below it jumped up, and a fast second click could land on the wrong row. Fixed by
   reserving the bar's height at all times and toggling only `visibility` (`.loading-batch-bar.is-empty{visibility:
   hidden}` in `public/assets/app.css`, `classList.toggle('is-empty', …)` + `aria-hidden` in `app.js`'s
   `updateLoadingBatchBar()`). Because this app's CSP has no `'unsafe-inline'` (F-14), the fix had to go through
   `app.css`, not an inline `style=`. Required re-pinning the two dark-mode byte-exact snapshot tests
   (`tests/v170_dm1_theme_tokens_test.php`, `tests/v170_dm2_dark_theme_test.php`) after mirroring the new rule into
   `tests/fixtures/theme_gallery_reference.css`, per the project's established process for that test pair.
2. **Loading-scan manual-entry placeholder** showed `-P03` instead of `-P01` as its example pallet suffix — cosmetic
   only, not tied to any test assertion. Fixed in `app/views/loading-scan.php`.
3. **Reference/CRN format wizard rejected a valid, consistent set of examples.** Reported sequence `2611NNR700120`,
   `2512NNR370016`, `2610NNR3D0035` failed analysis with "inconsistent", because the third example embeds a single
   letter inside what is otherwise the trailing digit counter (`3D0035`), which the tokenizer in `ref_infer()`
   (`app/core/references.php`) split into 5 tokens instead of 3, giving it a different shape from the other two.
   Fixed by adding a new segment type, `alnum` — a digit run with one embedded letter (e.g. `3C0009`, `3D0035`),
   already present in real production reference data. The tokenizer now reads `[0-9]+[A-Z][0-9]+` as a single
   token, and the shape-consistency check treats a plain digit run and an embedded-letter digit run as the same
   class (so one example reading `700120` and another reading `3D0035` at the same position is still one
   consistent pattern), while the per-position segment is only built as `alnum` (rather than `num`) when at least
   one of the three examples actually has the embedded letter there. Threaded through `ref_segments_valid()`,
   `ref_can_build_sh()`, `ref_regex()`, `ref_describe()`, `ref_example_text()`, and `lang/{en,pt,nl}.php`
   (`ref_seg_alnum_min/_exact/_range`). Covered by the new `tests/v170_ref_alnum_test.php` (reproduces the exact
   reported sequence end to end through `validate_shipment()`), plus two existing `tests/v140pl4_references_test.php`
   assertions adjusted to keep testing their original invariants (a literal customer reference string had leaked
   into a code comment and tripped the "no format hardcoded in app code" check; the "too many blocks" fixture
   needed two-letter blocks instead of one-letter blocks so the new tokenizer wouldn't legitimately fold it under
   the 12-segment limit).
4. **"Free format" SH numbers look like `NL2611-0002`.** Not a bug — this is the existing, intentional sequential
   numbering path (`sh_sequence_next($pdo, '-')` in `app/core/shipments.php`), used whenever an installation has no
   learned reference format (or a reference doesn't match one). The dash marks "no reference was used, this number
   came from the plain counter" as opposed to a reference-derived SH. With the `alnum` fix above, an installation
   whose references mix plain-digit and letter-embedded counters (like Felipe's) can now have its format learned
   directly, so switching to free format is no longer needed to accept the `…3D0035`-style references.

## 5. Open items (not part of this branch, tracked separately)

- F-08 (TOTP key and database backups must be kept apart) — operational, see `release/production/SECURITY.md`
  section 2/3/4. Not a code change; must be confirmed by whoever owns the production backup job.
- GitHub token revocation and MariaDB Cloud password rotation from the original 2026-11-23 incident — confirm
  status with Felipe before closing the incident fully.
- Test suite consolidation (147+ version-named test files) — housekeeping, not a release blocker.

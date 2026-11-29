# Audit 2026-11-29 — migration 016 checksum divergence (closed)

Status: **Closed: historical divergence, explained by an intentional, documented correction.**
Environment: production (`cmr.fnsolutions.online`).
Scope: `sql/migrations/016_customer_comma_spacing.sql` and its row in `schema_migrations` only. This record is
**not** a validation of overall database integrity.

## 1. Finding

The checksum stored in `schema_migrations` for `016_customer_comma_spacing.sql` does not match the SHA-256 of the
migration file currently deployed.

| | SHA-256 |
|---|---|
| Recorded in `schema_migrations` when the migration was applied (also in historical backups) | `fabe8f50660d55fc53908fd4321ec2d1991a8848574e0c599d496be594a06a04` |
| Current file `sql/migrations/016_customer_comma_spacing.sql` | `aead46e0cc8ec07cdf78d16d75c7b6ea419b308d3a0c737a38f6f91c651ba98f` |

Current file content (3 lines, harmless no-op):

```sql
-- No schema change is required for address comma normalization.
-- PDO::exec() must not receive a SELECT result set; use this harmless no-op.
DO 1;
```

## 2. Timeline

| Date | Event | Source |
|---|---|---|
| 2026-11-18 13:08:06 | Migration 016 (version 1.2.1 content) applied in production; checksum `fabe8f50…6a04` recorded in `schema_migrations`. | Production database and historical backups (reported by the operator) |
| Version 1.2.2 (date not established) | Migration 016 replaced with the `DO 1;` no-op. The normalization of 23 customer addresses had already been run manually in production and was not to be repeated in 1.2.2. | `PATCH_v1.2.2.md` (reported by the operator) |
| Version 1.2.2 | `CHECKSUMS-1.2.2.sha256` holds no entry for this migration. | Production file (reported by the operator) |
| 2026-11-21 | The first commit in the Git history (`8246bee`, baseline rev5) already holds the `DO 1;` version (`aead46e0…a98f`). No other version of the file exists in the Git history or in the recovery bundle. | Repository (verified) |
| 2026-11-29 | File unchanged at `3c00f92` (2.1.1) and at `main` (`23d2983`, 2.1.2). Investigation closed. | Repository (verified) |

## 3. Evidence

### 3.1 Verified independently (repository)

- The SHA-256 of `sql/migrations/016_customer_comma_spacing.sql` at `3c00f92` (2.1.1) and at `main` (`23d2983`) is
  `aead46e0cc8ec07cdf78d16d75c7b6ea419b308d3a0c737a38f6f91c651ba98f`, the same value reported for the production
  file.
- The repository and the recovery bundle hold only this single version of the file (blob `bca75de`), from the first
  commit (`8246bee`, 2026-11-21) onwards.
- `tests/cmr_v122_regression_test.php` asserts that migration 016 holds the `DO 1;` no-op and no `SELECT`, which
  confirms the change was intentional and is guarded by a test.
- `run_pending_migrations_locked()` in `app/core/migrations.php` decides what to run by version name only: a version
  already present in `schema_migrations` is skipped. The stored checksum is written once, on insert, and is never
  compared afterwards. The divergence therefore has no effect on how the application runs or updates.
- When migration 016 is applied, the runner also calls `normalize_existing_customer_addresses()`, which rewrites
  customer addresses and writes history entries. Re-applying 016 would run that normalization again.
- In the current code (`app/core/system_updates.php`, `app/views/integrity.php`), `CHECKSUMS*.sha256` covers only
  `app/`, `public/`, `lang/` and `bin/`. A missing entry for a file under `sql/` is expected by design and is not, on
  its own, evidence of anything. Whether version 1.2.2 used the same scope was not verified.

### 3.2 Reported by the operator, not re-verified in this audit

- The `applied_at` value (2026-11-18 13:08:06) and the stored checksum `fabe8f50…6a04` in the production
  `schema_migrations` table.
- The same checksum appearing in the historical backups.
- The SHA-256 `aead46e0…a98f` of the file on the production server.
- The content of `PATCH_v1.2.2.md` (not in the repository). It records the correction to `DO 1;` and the manual
  normalization of 23 customers.
- The absence of a migration 016 entry in `CHECKSUMS-1.2.2.sha256`.

### 3.3 Not verified (cryptographic and data checks that could not be completed)

- **Original content behind `fabe8f50…6a04`.** No copy of the version 1.2.1 migration file was available (it is
  not in the Git history, the recovery bundle or the 2.x packages), so the hash could not be recomputed from
  source.
- **Manual normalization.** Whether the 23 customer addresses are in the normalized state was not checked. No
  query was run to verify the final normalized state of the 23 customer records.
- **Database integrity as a whole.** No other `schema_migrations` row, table or data set was examined.
- **Deployment date of version 1.2.2.** Not established.

## 4. Conclusion

The divergence is historical. It is explained by the intentional correction of migration 016 in version 1.2.2,
which is documented in `PATCH_v1.2.2.md` and guarded by `tests/cmr_v122_regression_test.php`. The stored checksum
reflects the version 1.2.1 file that was actually applied on 2026-11-18. The current file reflects the corrected
no-op. No evidence of tampering was found within the scope of this audit.

## 5. Decisions

- **Do not re-run migration 016.** Do not delete or alter its `schema_migrations` row. Re-applying it would run
  the address normalization again.
- **Do not update the stored checksum** just to make the divergence disappear. `fabe8f50…6a04` is the accurate
  record of what was applied.
- **No corrective migration** is to be created.
- Any future checksum verification of `schema_migrations` must list migration 016 as a known, documented exception
  that points to this record.

## 6. Changes made during the investigation

No database write statement, migration, schema change, production file change or update mechanism change was
performed. Read-only SELECT queries were used during the investigation.

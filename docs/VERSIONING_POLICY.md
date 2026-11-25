# Versioning policy — fnControl

> Adopted 2026-11-25, alongside the 1.8.0 release. Written from the historical version audit of the same date
> (`docs/incident-2026-11-23-remediation.md` §5 and the project's Claude Docs audit trail). Changes to this file
> follow the same rule it describes in §7: proposed by whoever is doing the work, approved by Felipe.

## 1. Scheme

`MAJOR.MINOR.PATCH[-PRERELEASE]`, following [Semantic Versioning 2.0.0](https://semver.org/).

- **MAJOR** — breaks compatibility with an existing installation: an incompatible database change with no automatic
  migration path, removal of a feature, or a change to the update-engine or licence protocol (see §9–§10).
- **MINOR** — adds a feature, compatible with existing installations and their data.
- **PATCH** — fixes a bug or corrects documentation, with no new user-visible feature.
- **PRERELEASE** (optional) — `-alpha.N`, `-beta.N`, `-rc.N`. Never installed through the signed-update path in
  production (`app/core/system_updates.php` accepts any string matching
  `/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/`, so a prerelease identifier is syntactically valid — the restriction to
  manual/staging use is a release-process rule, not something the code enforces today).

## 2. Classifying a change

Before incrementing the version, check in order:

1. Does it add a screen, button, report, or flow the user did not have before? → at least **MINOR**.
2. Does it include a non-additive database migration (drops a column/table, changes a type incompatibly)? →
   **MAJOR**.
3. Is it only a bug fix, copy change, style change, or performance improvement, with no new feature? → **PATCH**.
4. Is it an urgent security fix that cannot wait for the next planned MINOR/MAJOR? → **PATCH**, see §3.

**Rule:** when a change mixes PATCH-level and MINOR-level content in the same release — as happened in 1.7.1 (§8) —
classify by the highest-weight item. The whole release becomes MINOR.

## 2a. Unpublished version numbers may keep accumulating changes

A version number only becomes fixed at the moment it is **published** — merged to `main` and tagged (§9). Before
that, a candidate version (one still on a release branch, like `1.8.0` on `release/1.7.3-sync` as of this writing)
may keep receiving further commits, including a new migration or another MINOR-level feature, **without**
incrementing the version number again for each one. §2's classification rule still decides the final version's
MAJOR/MINOR/PATCH level (by the highest-weight item across everything the published version will actually
contain), but it is evaluated once, at the point the candidate is actually released — not once per commit added
to it beforehand.

This is why migration 023 (the shipment-creation idempotency fix, added 2026-11-25) did **not** require bumping
the candidate past `1.8.0`, even though `VERSION` had already been set to `1.8.0` for an earlier, unrelated commit
on the same branch (the dark-mode feature): `1.8.0` had not yet been published when 023 was added, so it was still
open to absorb it. What this does require, and what was missed here until the post-implementation audit of commit
`67b1aca` caught it, is updating every document that stated a specific fact about the (still-open) candidate's
contents — `UPGRADE.md`, `ROLLBACK.md`, `docs/RELEASE_COMPATIBILITY.md` — the moment that fact changes. "The
version number does not need to change" is not the same as "the documentation does not need to change": the
documentation describes the candidate's actual current contents, which did change.

Once `1.8.0` is actually published (merged and tagged), this no longer applies: any further change, however
small, is a new version (§9's "no published tag is ever moved" is the enforcement mechanism).

## 3. Security releases and hotfixes

A security hotfix is PATCH, even when urgent, **unless** the fix requires a schema change or removes an insecure
feature outright — then it is MAJOR, and is communicated as such regardless of urgency.

## 4. Database migration numbering

Migrations live in `sql/migrations/NNN_description.sql`, numbered sequentially and independent of the app's
MAJOR.MINOR.PATCH number (currently through `023_shipment_create_attempts.sql`). A release's changelog entry
should state which migration number it expects to be the last one applied; this is not automated today and is a
documentation step, not a code check.

**2026-11-25 addendum:** `docs/RELEASE_COMPATIBILITY.md` briefly stated "1.8.0: no new migration" before migration
023 was added to the same, still-unpublished `1.8.0` branch in a later commit — see §2a below for why that was not
itself a policy violation, and why the fix was to correct the documentation rather than bump the version.

## 5. Update-engine protocol compatibility

The update engine (`app/core/system_updates.php`) uses manifest **format 2**:

- Every manifest declares `version` and `requires`, both matching `/^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$/`.
- The installed `VERSION` must equal the manifest's `requires` **exactly** (string equality) or the update is
  refused — upgrades cannot skip versions.
- `version_compare($manifest.version, $installed, '<=')` must be false — a package can never declare a version
  that does not strictly exceed the installed one.
- The manifest's `base` map lists the SHA-256 of every file the installed tree is expected to have before any
  file is touched; a mismatch refuses the update before any write.

**Any change to this format (field names, the comparison rule, the hashing scheme) is MAJOR.** It breaks every
already-issued, already-signed package's ability to apply against a tree expecting the old format, and breaks
already-installed trees' ability to verify a new one.

## 6. Licence-protocol compatibility

The licence check (`app/core/license_online.php`, `product_update_public_keys()` in `app/core/product.php`) and
the signing keys it trusts are versioned independently of the app. Any change to the licence-check protocol, the
trusted-key set, or what the licence server returns is MAJOR for the same reason as §5: it can strand installed
and signing sides on incompatible expectations. A key *rotation* that keeps the protocol and message format
unchanged is not itself a MAJOR change, but must still go through human approval (§7) and a compatibility note in
`docs/RELEASE_COMPATIBILITY.md`.

## 7. Human release approval

No version increment, merge into `main`, or signed package is produced without the owner's (Felipe's) explicit
confirmation. When an AI assistant participates in development, it may **propose** a classification and a next
version number against this policy — including flagging a mismatch like §8 below — but the decision and the
execution of the merge, the tag, and the signed build stay with a human. This mirrors the existing
`docs/RELEASE_PROCESS.md` steps; this policy does not change that process, it documents the version-numbering
part of it.

## 8. Known historical exception — 1.7.1

The historical audit (2026-11-25) found that **1.7.1** absorbed two feature-adding commits while `VERSION` still
read `1.7.1` (not yet incremented), and was published as a PATCH-numbered release even though part of its content
would, under this policy's §2 rule, classify as MINOR. This is recorded here as a **known, accepted exception**,
not a defect to be corrected:

- **1.7.1's identifier is not renamed, retagged, or reused.** It is a published, installed version; changing it
  retroactively would invalidate already-signed packages and already-recorded update history (see §5).
- No retroactive action is taken against this release.
- This policy exists specifically so the pattern is not repeated: see the checklist in §2.

## 9. Git tag conventions

- Every published version receives an annotated tag `vMAJOR.MINOR.PATCH`, created **at the moment of merging into
  `main`**, not retroactively.
- Release branches are named `release/X.Y.Z-description`.
- No published tag is ever moved, deleted, or recreated pointing at a different commit.
- Three published versions (1.6.0, 1.6.1, 1.7.3) currently have no tag; §10 of this project's historical audit has
  the exact recovery commands. Creating them is metadata-only (it changes no file and no behaviour) but is still a
  separate, approved action — not a side effect of adopting this policy.

## 10. Changelog synchronization

Every published version needs an entry in **both**:

- `CHANGELOG.md` — technical, for developers.
- `app/data/changelog.php` — user-facing, three languages (en/pt/nl).

Both lists must cover the same set of versions. The historical audit found `app/data/changelog.php` missing
entries for 1.4.0, 1.5.0, 1.6.0, 1.6.1, and 1.7.0 — closing that gap is tracked as a separate backlog item, not
part of adopting this policy.

## 11. Package version requirements

A package's `requires` field is the exact version it may be applied on top of (§5). Consequently:

- A package is never built to "skip" an intermediate version silently when that version introduced a required
  migration. If skipping is needed, the package must include every intermediate migration itself.
- `bin/fncontrol-build-update.php` computes `requires` and `version` from two real git trees (never a working
  copy with local changes), per `docs/RELEASE_PROCESS.md` §2.

## 12. What this policy does not cover

This policy governs the *application's* version number. It does not define a database-schema version independent
of `VERSION` (§4 notes this as a gap, not yet closed), and it does not cover versioning of the `fnAdmin` module,
which is separate code the auditor did not have access to in this session.

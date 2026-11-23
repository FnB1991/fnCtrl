# fnctrl — Decision Log
Official, append-only record of decisions formally approved or formally
deferred by the project owner. Pending recommendations and the current
project status are in `FNCTRL_ENGINEERING_DECISIONS.md`; the system is
described in `FNCTRL_PROJECT_CONTEXT.md`.

## Rules
1. An entry requires Felipe's explicit approval. A favourable review by
   ChatGPT is a condition, not an authorization.
2. Entries are never edited. A correction is a new entry that states
   "Supersedes DL-xxx"; the old entry's status becomes `Superseded`.
3. **Date** is the date the decision was taken, not the date it was
   recorded. It is given only when supported by evidence; otherwise
   `Not established`.
4. **Rationale** is given only when it was recorded; otherwise
   `Not recorded`.
5. Creating or editing a document is documentation activity, not a decision,
   unless the owner approved a rule.
6. No entry is presumed from code, comments or file history.

## Fields
ID · Date · Decision Type · Decision · Scope · Rationale · Approved by ·
Evidence · Status

Decision Type: `Governance` · `Approval` · `Implementation Authorization` ·
`Deferral` · `Closure`.
Status: `Approved` · `Deferred` · `Closed` · `Superseded`.
`Closed` means the authorized work was completed and formally closed; it does
not cancel the decisions it implemented.

## Entries

### DL-001 — Governance v2.0
- Date: 2026-11-21
- Decision Type: Governance
- Decision: `CLAUDE.md` v2.0 and `FNCTRL_ENGINEERING_DECISIONS.md` applied as
  the engineering and governance rules (roles, frozen updater, production
  restrictions).
- Scope: governance documents only. The documents state that their approval
  does not unfreeze the updater, authorize database changes or start any
  implementation.
- Rationale: Not recorded
- Approved by: Felipe
- Evidence: owner's instruction to apply Governance v2.0 with its content;
  statement in both documents
- Status: Approved

### DL-002 — DM-1 colour tokens
- Date: 2026-11-21
- Decision Type: Approval
- Decision: DM-1 approved. `public/assets/app.css`: 155 tokens + 17 base
  variables; expansion byte-identical to the frozen reference.
- Scope: `app.css` SHA-256
  `96fcea93fd9da756d9961b6bee87b94c405a12dc61b4923cb11b8eca1472ca12`
- Rationale: Not recorded
- Approved by: Felipe
- Evidence: owner's approval after the DM-1 review
- Status: Approved

### DL-003 — DM-2 Decision 1: visual direction
- Date: 2026-11-21
- Decision Type: Approval
- Decision: navy + teal visual direction for the dark theme.
- Scope: DM-2
- Rationale: Not recorded
- Approved by: Felipe
- Evidence: DM-2 Technical Plan Revision 6, §13 (Decision 1), §4
- Status: Approved

### DL-004 — DM-2 Decision 2: four non-variable declarations
- Date: 2026-11-21
- Decision Type: Approval
- Decision: four additional CSS declarations, restricted to the four listed.
- Scope: DM-2; plan §8.3
- Rationale: without them, dialogs measured 1.18:1 (plan §14, risk 3)
- Approved by: Felipe
- Evidence: plan Revision 6, §13 (Decision 2), §8.3
- Status: Approved

### DL-005 — DM-2 Decision 3: DM-1 test adjustment and fixtures
- Date: 2026-11-21
- Decision Type: Approval
- Decision: minimal change to `tests/v170_dm1_theme_tokens_test.php`, plus
  fixtures. Conditions: every DM-1 check stays effective; only the delimited
  DM-2 block is excluded; the test verifies the block is at the end; no
  assertion removed or weakened.
- Scope: DM-2; plan §3.1
- Rationale: the existing checks fail as soon as any dark block exists (plan §3.1)
- Approved by: Felipe
- Evidence: plan Revision 6, §13 (Decision 3), §3.1
- Status: Approved

### DL-006 — DM-2 Decision 4: fixed colour literals (Option A)
- Date: 2026-11-21
- Decision Type: Approval
- Decision: the two pinned colour literals stay unchanged in both themes;
  the historical tests that pin them are not modified.
- Scope: DM-2; plan §8.4
- Rationale: non-text indicators; both pass 3:1 in dark (plan §8.4)
- Approved by: Felipe
- Evidence: plan Revision 6, §13 (Decision 4), §8.4
- Status: Approved

### DL-007 — DM-2 Decision 5: Ctrl+P printing in DM-2
- Date: 2026-11-21
- Decision Type: Approval
- Decision: a print restoration inside `@media print` is included in DM-2,
  so an app page printed in the dark theme uses light colours.
- Scope: DM-2; plan §8.5. Browser printing only; PDF generation is not involved.
- Rationale: browsers usually drop backgrounds when printing (plan §8.5)
- Approved by: Felipe
- Evidence: plan Revision 6, §13 (Decision 5), §8.5
- Status: Approved

### DL-008 — DM-2 Decision 6: PDF regression
- Date: 2026-11-21
- Decision Type: Deferral
- Decision: the PDF regression test is deferred to DM-4 as an acceptance
  item. It is not reported as done in DM-2.
- Scope: DM-4 acceptance. Deferral is not an authorization of DM-4.
- Rationale: DM-2 uses no database and generates no PDF (plan §9.4)
- Approved by: Felipe
- Evidence: plan Revision 6, §13 (Decision 6), §9.4, §12
- Status: Deferred

### DL-009 — Placeholder colour when printing in the dark theme (Option A)
- Date: 2026-11-21
- Decision Type: Approval
- Decision: the documented difference is accepted: `#596C7F` in dark print
  vs the browser default `#757575` in light print; no additional declaration.
- Scope: DM-2; plan §8.5. Distinct from DL-006 despite the shared option name.
  For widths ≤ 760 px, see DL-012.
- Rationale: Not recorded
- Approved by: Felipe
- Evidence: plan Revision 6, §13 (item 7), §8.5
- Status: Approved

### DL-010 — DM-2 implementation authorized
- Date: 2026-11-21
- Decision Type: Implementation Authorization
- Decision: DM-2 implementation authorized against Technical Plan
  Revision 6, SHA-256
  `a882489b782838c4ef402b7624854badae71d2d6783af3fa5d53062d24e2aacf`,
  respecting its scope, initial checks and governance conditions.
- Scope: DM-2 only
- Rationale: Not recorded
- Approved by: Felipe
- Evidence: owner's written authorization
- Status: Approved

### DL-011 — Removal of the DM-2 END marker
- Date: 2026-11-21
- Decision Type: Approval
- Decision: the DM-2 block runs to the end of `app.css` without an END marker.
- Scope: DM-2 implementation
- Rationale: test `v127pl2` requires the file to end with `}`
- Approved by: Felipe
- Evidence: owner's answer during implementation
- Status: Approved

### DL-012 — Narrow-screen print rule
- Date: 2026-11-21
- Decision Type: Approval
- Decision: `@media print and (max-width:760px)` sets `--muted` to the light
  `#AFC0D0` for the global search placeholder in the dark theme, mirroring
  the light `max-width:760px` rule.
- Scope: DM-2 implementation; protected by 760/761 px boundary tests
- Rationale: measured 2.82:1 without it; 8.20:1 with it
- Approved by: Felipe
- Evidence: owner's answer during implementation; boundary evidence in
  `dm2_impl_r2.zip`
- Status: Approved

### DL-013 — DM-2 closed
- Date: 2026-11-21
- Decision Type: Closure
- Decision: DM-2 closed and approved. Final `app.css` SHA-256
  `79df6222a92da415d747d3ae7dfcda8500c112318bcc22177c9cdf8a73ea26d4`;
  delivery `dm2_impl_r2.zip`; 8 files as listed in the diff.
- Scope: DM-2 only. It does not authorize DM-3, DM-4, packaging, release or
  deployment. Caveats: PHPStan and Pest were not run and are not considered
  passed.
- Rationale: favourable independent technical review (a condition, not the
  approval)
- Approved by: Felipe
- Evidence: owner's closure message
- Status: Closed

### DL-014 — Approved history separated from current project status
- Date: 2026-11-21
- Decision Type: Governance
- Decision: in `FNCTRL_ENGINEERING_DECISIONS.md`, the history of approved
  decisions is kept separate from the current operational state (DM-3, DM-4,
  Update Engine, production), which goes in a section named
  "Current Project Status". None of the 14 pending decisions is promoted.
- Scope: documentation governance
- Rationale: Not recorded
- Approved by: Felipe
- Evidence: owner's adjustments when authorizing the update of
  `FNCTRL_ENGINEERING_DECISIONS.md`
- Status: Approved

### DL-016 — Language standardization deferred
- Date: 2026-11-21
- Decision Type: Deferral
- Decision: the existing documents are not translated in full now; language
  standardization is a separate documentation task, to be done when the
  remaining documents are reviewed.
- Scope: documentation. Deferral is not an authorization to translate.
- Rationale: keep the content correct and avoid unnecessary changes
- Approved by: Felipe
- Evidence: owner's message after the update of `FNCTRL_ENGINEERING_DECISIONS.md`
- Status: Deferred

### DL-017 — CRN/PO uniqueness scope: one installation = one warehouse (plan D8)
- Date: 2026-11-22
- Decision Type: Architecture
- Decision: each FNCTRL installation represents one warehouse. PO is unique
  within an installation; the same PO may exist in different installations.
  CRN remains globally unique within an installation. No `warehouses` entity
  and no `warehouse_id` column.
- Scope: CRN/PO data model (stage 1). Plan item D8 in
  `FNCTRL_PLANO_TECNICO_REFERENCIAS.md` (status changed from pending to approved).
- Rationale: the product has no warehouse entity; the settings are one sender
  and one place per installation. The table-level unique key on `po_key`
  already gives uniqueness per installation, so no multi-warehouse design is needed.
- Approved by: Felipe
- Evidence: formal approval message of 2026-11-22; static inspection of
  `sql/schema.sql`, `sql/migrations/023_crn_po_model.sql` and
  `app/core/shipments.php` (`shipment_refs_assert_available`).
- Status: Approved. This does not declare stage 1 approved; that depends on
  validation on MariaDB 11.8.

### DL-018 — CRN/PO model stage 1 approved after MariaDB 11.8 validation
- Date: 2026-11-22
- Decision Type: Approval
- Decision: stage 1 of the CRN/PO model is approved: PO-only lines, PO
  uniqueness per installation (DL-017) and migration 023 as delivered.
- Scope: stage 1 only. Stage 2 is neither started nor approved. Migration 023
  is not changed. No production database was touched.
- Rationale: the mandatory validation ran on MariaDB 11.8.6 with a disposable
  database per scenario: 68/68 checks PASS over 21 scenarios, no FAIL and no
  MISMATCH. S1, S2, S16 and S20 pass. The direct write to the generated
  `po_key` fails with errno 1906. The driver applied 14 migrations (010..023)
  and marked 10 files of 001..009.
- Evidence: execution `evidence-2026112221154030444` (run
  `2026112221154030444`); details in `FNCTRL_ENGINEERING_DECISIONS.md` (same date)
  and in `RELATORIO_CORRECOES.md` of the validation kit, Rodada 4.
- Recorded observations (accepted, not blocking):
  1. The validation user has the global `PROCESS` privilege. The kit needs it
     to check the other sessions of its own run. It exists only on the test
     server and is not a production requirement.
  2. The `try_exec` handler also catches warnings (SQLWARNING). A warning
     raised by a statement expected to succeed is recorded as FAIL. The effect
     is conservative: it cannot produce a false PASS.
- Approved by: Felipe
- Status: Approved

### DL-019 — CRN/PO stage 2 business rules
- Date: 2026-11-22
- Decision Type: Approval
- Decision: the following rules are approved for stage 2 of the CRN/PO model:
  1. The PO of a reference line is printed on the CMR whenever the line has a
     PO, for any customer (Amazon and non-Amazon), provided the existing CMR
     layout keeps the other fields intact.
  2. Shop Orders: no new workflow is created. The term has no definition in
     the repository; it is an open gap and is not implemented.
  3. PO normalization is unchanged (trim and upper case). Separators are not
     removed and the uniqueness model is not changed.
  4. A cancelled shipment keeps its CRN and PO reserved. References are not
     released automatically on cancellation.
  5. A correction that replaces or removes an issued reference needs a
     justification of at least 10 characters.
  6. The existing `admin` role is the authority for replacing or removing an
     issued reference. No new permission is created.
- Scope: the business rules of stage 2 only. Stage 2 is not declared complete
  by this entry; that depends on the MariaDB 11.8 validation. Stage 3 is not
  approved. Migration 024 (archive table) is governed by the stage 2 work.
- Rationale: recorded by Felipe in the stage 2 instruction of 2026-11-22.
  Rationale for each item beyond that is not recorded.
- Approved by: Felipe
- Evidence: the stage 2 instruction message of 2026-11-22; commit `4b580b0`
  and the commit that follows it on branch `feat/crn-po-model-stage2`.
- Status: Approved

### DL-020 — CRN/PO stage 2: final decisions on print, labels, Shop Orders and changelog
- Date: 2026-11-22
- Decision Type: Approval
- Decision:
  1. CMR PO font size: up to 10 pt (maximum). The PO box keeps its position; the
     text is reduced only when it does not fit, down to the existing 5 pt floor.
  2. Pallet labels: the PO is printed for customers other than Amazon too, when
     a line has a CRN and a PO ("CRN · PO ..."). Amazon labels keep the PO only.
  3. Shop Orders: investigated, not implemented. The repository, the CMR, the
     database and the documentation contain no "Shop Orders" term or
     classification. The CMR "Goods" field (`goods`) is free text with the default
     "Computer parts"; the sample data lists four example goods values. None of
     this is a classification named Shop Orders. No workflow was created.
  4. Direct HTTP POST test for replacing or removing issued references: approved.
     Not executed in this session (see the stage 2 status in ENGINEERING_DECISIONS).
  5. Changelog: a new "Unreleased" section, with no release version. The
     existing top version (1.3.0) is not changed.
- Scope: presentation and changelog decisions of stage 2. No change to the
  business rules of DL-019. Stage 2 is not declared complete by this entry.
- Rationale: recorded from Felipe's stage 2 final decision message of 2026-11-22.
- Approved by: Felipe
- Evidence: commits on `feat/crn-po-model-stage2` after `f098517`; test files
  `tests/crn_po_stage2_cmr_test.php` and `tests/crn_po_stage2_labels_test.php`.
- Status: Approved (items 1, 2, 3 and 5). Item 4 is approved; its execution is pending.

### DL-021 — CRN/PO stage 2: loaded shipments, cancellation, label layout and PO minimum size
- Date: 2026-11-22
- Decision Type: Approval
- Decision:
  a. A shipment that has been loaded at least once is never corrected again, even
     after a loading revert, for any user, administrators included (invariant I1 of
     the technical plan). The first confirmed loading is stored in
     `shipments.first_loaded_at`, kept by COALESCE and never cleared, and is set by
     migration 025 for existing shipments from their loaded time or their
     `Loaded` and `Loading reverted` history events.
  b. Cancelling a printed shipment keeps its CRN and PO reserved. This confirms
     decision 4 of DL-019. Nothing is archived on cancellation.
  c. CRN and PO stay on one line on pallet labels for now. Physical validation with
     real labels is required. If the result is not legible, two lines are to be
     implemented, keeping the CRN and the PO identifiable. Not implemented yet.
  d. The PO on the CMR has a minimum font size of 7 pt. The text is never drawn
     below 7 pt. A PO that does not fit at 7 pt is shortened with "..."; the full
     value stays in the database.
- Scope: business rules of loading and presentation for stage 2. Stage 2 is not
  declared complete by this entry; the MariaDB validation of the new commit and the
  HTTP test are still pending.
- Rationale: recorded from Felipe's answers of 2026-11-22 to the open items.
- Approved by: Felipe
- Evidence: migration `025_shipment_first_loaded.sql`; tests S11 (MariaDB) and the
  CMR floor check in `tests/crn_po_stage2_cmr_test.php`.
- Status: Approved (a, b, c, d). Implementation of (a) and (d) in this commit; (c) pending
  physical validation.

### DL-022 — CRN/PO stage 2: technical closure with recorded operational pendencies
- Date: 2026-11-23
- Decision Type: Approval
- Decision:
  1. Stage 2 is closed technically on commit `d2c4d9a` of `feat/crn-po-model-stage2`,
     on the evidence listed below.
  2. Physical validation of labels with CRN and PO on one line (DL-021, item c) stays
     pending as an operational validation. It is not recorded as physically approved.
  3. The failure of `tests/v161_update_apply_regression_test.php` in the WSL test
     environment is accepted as an environment pendency (see FNCTRL_ENGINEERING_DECISIONS,
     2026-11-23). It is not classified as a pass. The test is not weakened.
  4. `FNCTRL_PLANO_TECNICO_REFERENCIAS.md` is not deleted. Its status is in
     `FNCTRL_REFERENCIAS_STATUS_CONSOLIDADO.md`. Deleting the original needs Felipe's
     authorization.
  5. Stage 3 and Dark Mode are neither approved nor started.
- Scope: closure of stage 2 only. No new business rule.
- Rationale: Felipe's closure instruction of 2026-11-23.
- Approved by: Felipe
- Evidence:
  - HTTP test `tests/crn_po_stage2_http_test.php` against the local test server on WSL:
    18 passed, 0 failed, on `d2c4d9a`.
  - MariaDB 11.8.6 test `tests/crn_po_stage2_mariadb_test.php`: ALL OK, scenarios S1 to
    S14, on `d2c4d9a`.
  - Full suite `php bin/run-tests.php` on `d2c4d9a`: lint 215/215; tests 130/131. The
    failing test is `v161_update_apply_regression_test.php`. PHPStan and Pest not installed.
  - The same three checks of `v161` fail on `8246bee`, the base of the branch. No commit
    of the branch changes `app/core/system_updates.php` or that test.
- Status: Approved. Stage 2 is closed technically. Items 2, 3 and 4 stay open.

## Not recorded on purpose
- The 14 pending decisions in `FNCTRL_ENGINEERING_DECISIONS.md`: no formal approval.
- Update Engine 1C.x work: no evidence of owner approval. Code comments are
  not authorization. The Update Engine remains frozen.
- DM-1 implementation authorization: only the final approval is evidenced (DL-002).
- Creation of `FNCTRL_PROJECT_CONTEXT.md` and its §7 correction:
  documentation activity, not a decision.

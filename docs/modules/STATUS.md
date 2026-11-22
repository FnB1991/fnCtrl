# fnctrl — Module Status
Status of each functional area in the working copy, as of 2026-11-21.
Context: `FNCTRL_PROJECT_CONTEXT.md` (removed in the transition to Framework 3.0; historical reference, last version in commit `8246bee`). Decisions: `FNCTRL_DECISION_LOG.md`.
Current authorizations: "Current Project Status" in
`FNCTRL_ENGINEERING_DECISIONS.md`.

## How to read this document
Five independent dimensions; none implies another.

| Dimension | Values |
|---|---|
| Code | Implemented · Partial · Not implemented |
| Tests | Test files found · None found · Not applicable |
| Approval | Decision Log entry · No record · Not authorized |
| Operational | Active · Frozen · Planned · Not applicable · Not verified |
| Production | Not verified |

- **Code** describes the working copy only, verified by static inspection.
- **Test files found** means files exist in `tests/`; it does not demonstrate
  coverage. The full suite was last run during DM-2.
- **No record** means no Decision Log entry exists. Most features were
  delivered before the Decision Log started (2026-11-21), so it is not a
  rejection. **Not authorized** is used only where an explicit restriction
  is recorded.
- **Planned** is used only for formally approved planning. No row uses it today.
- **Source:** `Code` = verified in code; `SPEC` = the row exists because
  `docs/SPEC.md` describes it; `Plan` = the row reflects an approved or
  documented project plan. Neither a SPEC reference nor a plan implies
  implementation authorization.
- Production is never verified by this document.

## Status

| # | Module / area | Source | Code | Tests | Approval | Operational | Production |
|---|---|---|---|---|---|---|---|
| 1 | Shipments: SH, references, correction, cancellation, history, search, export | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 2 | CMR printing and per-printer calibration | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 3 | Pallet labels with signed QR | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 3a | Label templates | Code | Partial (table only, unused) | None found | No record | Not applicable | Not verified |
| 4 | Dock: loading list and QR scanning (online) | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 4a | Offline scanning with sync | SPEC | Not implemented | Not applicable | No record | Not applicable | Not verified |
| 5 | Customer verification (VIES, Nominatim) | Code | Implemented | Test files found | No record | Not verified (external services not checked) | Not verified |
| 6 | Master data: customers, carriers, references | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 7 | Users, permissions, login, TOTP 2FA | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 8 | Licensing (signed licence, online check) | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 9 | Installer (CLI) and setup wizard | Code | Implemented; no web installer | Test files found | No record | Not verified | Not verified |
| 10 | Database migrations (runner, Update database page) | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 11 | Update Engine | Code | Implemented | Test files found | No record (1C.x: no approval evidenced) | **Frozen** | Not verified |
| 12 | Dark mode CSS (tokens, dark palette) | Code | Implemented (CSS only) | Test files found | DL-002 (DM-1 foundation); DL-003–DL-007, DL-009–DL-013 (DM-2) | Not active (nothing sets `data-theme`) | Not verified |
| 12a | Dark mode activation (DM-3) | Plan | Not implemented | Not applicable | Not authorized | Not applicable | Not verified |
| 12b | Dark mode acceptance, PDF regression (DM-4) | Plan | Not implemented | Not applicable | Not authorized; PDF regression deferred here (DL-008) | Not applicable | Not verified |
| 13 | Appearance: system logo, label logo | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 13a | Palettes, accent colour, watermark | SPEC | Not implemented | Not applicable | No record | Not applicable | Not verified |
| 14 | Admin tools: integrity, settings, changelog page | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 15 | Interface languages en / pt / nl | Code | Implemented | Test files found | No record | Not verified | Not verified |
| 16 | eCMR / eFTI | SPEC | Not implemented | Not applicable | No record | Not applicable | Not verified |

## Evidence per row
Paths are relative to the repository root; tests are in `tests/`.

1. **Shipments:**
   - Views: `app/views/new.php`, `shipments.php`, `detail.php`, `search.php`,
     `history.php`, `print-docs.php`.
   - Core: `app/core/shipments.php`, `references.php`,
     `helpers.php:229` (`sh_from_crn()`).
   - JS: `public/assets/shipment-form.js`, `shipments.js`.
   - Migrations: 001, 002, 007, 017, 019.
   - Tests: `shipments_pagination_v124`, `shipments_schema_columns`,
     `export_permissions`, `export_permission_override`,
     `v125_history_events`, `v140pl4_references`.
2. **CMR:**
   - Core: `app/core/documents.php`, `pdf.php`; `app/Lib/FPDF`.
   - Views: `page-setup.php`, `print-docs.php`.
   - Data: `app/data/cmr_field_positions_mm.csv`.
   - Migrations: 008, `009_cmr_carton_unit`, 020.
   - Tests: `cmr_v122_regression`, `v127pl25_calibration`,
     `v126_page_setup_changelog`.
3. **Labels:**
   - Core: `documents.php:59` (`render_labels_pdf`), `:163` (`labels_pdf`),
     `:173` (`label_test_pdf`); QR payload `code.token` with
     `helpers.php` `pallet_token()` (HMAC-SHA256); `app/Lib/QR`.
   - View: `label-test.php`.
   - Migration: 005.
   - Tests: `pl5_pdf_missing_sh`, `v127pl25_visual_texts`,
     `v130pl1_scan_integration`.

   3a. **Label templates:** `CREATE TABLE label_templates` in
   `sql/schema.sql:75` and `009_label_templates.sql`; no reference in `app/`;
   no test.
4. **Dock:**
   - Views: `loading.php`, `loading-scan.php`.
   - Core: `app/core/scanning.php`.
   - JS: `public/assets/loading-scan.js`.
   - Migrations: 004, 006, 018.
   - Licence gate: `license.php:173` (`loading.*` requires `dock`).
   - Tests: `v130pl1_scan_integration`, `v130pl1_scan_js_runtime`,
     `v130pl2_dock_improvements`, `v130pl3_loading_flow`,
     `v130pl3_mark_loaded_rule`, `loading_dashboard_v123`,
     `loading_cell_wrapper_pl2`.

   4a. **Offline scanning:** `docs/SPEC.md` §14 phase 2. No service worker,
   `indexedDB` or `navigator.onLine` in `public/` or `app/views/`.
   `localStorage` in `public/assets/app.js` is used only for session events.
5. **Customer verification:**
   - Core: `app/core/customer_verification.php:142` (Nominatim), `:210` (VIES).
   - View: `customers-review.php`.
   - JS: `public/assets/customer-review.js`.
   - CLI: `bin/fncontrol-verify-customers.php`.
   - Migration: 021.
   - Tests: `v126_customer_verification`, `v127pl13_vies_units`,
     `v126pl6_osm_failure`, `v127pl11_osm_guard`, `v127pl12_verify_hardening`.
6. **Master data:**
   - Views: `customers.php`, `carriers.php`, `references.php`.
   - Core: `customer_quality.php`, `references.php`.
   - JS: `public/assets/customers.js`.
   - Migrations: 016, 022.
   - Tests: `v130pl6_carrier_address`, `v130pl6_carrier_csv_import`,
     `v127_customer_normalization`, `address_normalization`.
7. **Users and authentication:**
   - Views: `users.php`, `password.php`, `user-dialog.php`.
   - Core: `auth.php`, `totp.php`.
   - JS: `public/assets/admin-users.js`.
   - Migrations: 011–015.
   - Tests: `totp_crypto`, `totp_login_flow`, `totp_migration_runner`,
     `totp_rfc6238`, `totp_static_security`, `totp_view_render`,
     `login_throttle_unit`, `admin_permissions_effective`,
     `admin_session_revocation`.
8. **Licensing:**
   - Core: `license.php`, `license_online.php`, `product.php`.
   - View: `license.php`.
   - CLI: `bin/fncontrol-license-check.php`.
   - Tests: `v140pl2_licenses`, `v140pl6_license`, `v150_license_online`,
     `v160_license_page`.
9. **Installer:**
   - CLI: `bin/fncontrol-install.php`.
   - Core: `install.php`.
   - View: `setup.php`.
   - `public/install/` absent.
   - Tests: `v140pl1_installer`, `installer_view_smoke`, `v140pl1_setup_wizard`.
10. **Database migrations:**
    - Core: `migrations.php`, `migration_journal.php`, `sql_statements.php`.
    - View: `update-database.php`.
    - JS: `public/assets/update-database.js`.
    - Migrations: 23 files in `sql/migrations/`.
    - Checksum stored, never compared: `migrations.php:39-45`.
    - Tests: `v161_migration_journal`, `v161_migration_sql_splitter`,
      `totp_migration_runner`.
11. **Update Engine:**
    - Core: `system_updates.php`.
    - View: `system-update.php`.
    - JS: `public/assets/system-update.js`.
    - CLI: `bin/fncontrol-update-sign.php`.
    - Tests: `v140pl6_update_signing`, `v161_update_apply_regression`,
      `v161_update_rollback`; fixtures `update_apply_scenario.php`,
      `update_rollback_scenario.php`.
    - Frozen: section "Áreas congeladas" and the row "Update Engine
      (updater) | Frozen" in section "Current Project Status" of
      `FNCTRL_ENGINEERING_DECISIONS.md`; `FNCTRL_PROJECT_CONTEXT.md` §7 (historical reference: that document was removed in the transition to Framework 3.0)
      ("Frozen … operational readiness is not approved") and §10. The code
      exists; its use and evolution remain frozen.
12. **Dark mode CSS:**
    - `public/assets/app.css` (DM-2 block from line 1313).
    - Tests: `v170_dm1_theme_tokens`, `v170_dm2_dark_theme`.
    - No `data-theme` in any PHP file under `app/` or `public/`.

    12a / 12b. DM-2 Technical Plan Revision 6 (DM-3 dependencies; DM-4
    acceptance items); DL-008; "Current Project Status".
13. **Appearance:**
    - Settings `system_logo_path`, `label_logo_path`; view `settings.php`.
    - Tests: `settings_svg_sanitization`, `admin_view_action`.

    13a. `docs/SPEC.md` §12. No palette, accent-colour or watermark setting
    among the settings read by the code.
14. **Admin tools:**
    - Views: `integrity.php`, `settings.php`, `changelog.php`;
      `app/data/changelog.php` (stops at 1.3.0).
    - Tests: `v127pl21_changelog`, `admin_settings_cache`.
15. **Languages:**
    - `lang/en.php`, `pt.php`, `nl.php`.
    - Tests: `lang_keys`, `v127pl21_translation_placeholders`,
      `dashboard_translations`.
16. **eCMR / eFTI:** `docs/SPEC.md` §1 and §14 ("Futuro"). No reference to
    eCMR or eFTI in `app/` or `lang/`.

## Open items that are not modules
- the 14 pending decisions (`FNCTRL_ENGINEERING_DECISIONS.md`);
- PHPStan and Pest not run (DL-013 caveat);
- language standardization deferred (DL-016).

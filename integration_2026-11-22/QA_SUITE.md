> **Nota de estado (09:05 UTC):** esta suíte de QA foi preparada sobre o consolidado rev1 (131 testes). O consolidado atual é o **rev4.1**, com 133 testes: entram `v170_migration_dynamic_sql_test.php` e `v170_migration_admin_extended_test.php` (este com os casos de `ALTER PACKAGE`/`ALTER PACKAGE BODY` do round4.1). Os caminhos `evidence/` citados abaixo estão em `historico/rev1/evidence/`. O checklist manual e o plano do Backup B+ continuam válidos, porque o noturno e o UE não mudaram.

> **Nota do coordenador (integração, 2026-11-22 ~07:40 UTC), que prevalece sobre o texto abaixo onde houver diferença:**
> - O MariaDB 10.11 descartável foi instalado no sandbox durante a integração; por isso o agente viu o `v170_update_engine_mariadb_test` rodar (22/22) e a primeira execução da suíte do coordenador viu SKIP. As duas saídas estão em `evidence/`.
> - O trigger composto do B25 **já rodou em MariaDB real descartável (10.11.14)**: `tools/b25_executor_mariadb_check.php`, 51/51 PASS, cobre SIGNAL nos UPDATEs proibidos, DELETE, limpeza de IP permitida e paridade PHP×SQL no caso com tab (`evidence/b25_executor_mariadb_check_10.11.out`). Em **11.8 continua NOT RUN**.
> - O plano do Backup B+ (§4) segue a rev3; a rev3.1 (outra frente) só muda a persistência da tupla no inventário e é complementar a `update_engine/backup_triggers/DEPENDENCIAS_E_PREPARACAO_TESTES.md`.

# FNCTRL — Suíte de QA (árvore consolidada sim79: UE rodada 2 + B25 executor + overnight)

Data: 2026-11-22 · Autor: agente de QA (Claude Code) · Estado do documento: **preparação**. Nenhum código ou arquivo existente foi alterado.

## 0. Base, convenções e o que foi executado por este agente

| Item | Valor |
|---|---|
| Árvore consolidada (somente leitura) | `scratchpad/merge/cons/sim79` — 3014 arquivos; manifesto SHA-256 tirado antes e depois deste trabalho: **idêntico** (`agents/qa/runs/cons_before.sha256`) |
| Hashes de referência | `app/core/sql_statements.php` `c8fd2daa…` (= B25 executor round1; no rev4 atual: `fda611b6…`, round4) · `app/core/system_updates.php` `aa50976d…` (= UE rodadas 1/2) · `VERSION` 1.6.0 |
| Cópia de trabalho do QA | `scratchpad/agents/qa/tmp/sim79` (cópia integral; única diferença depois da execução: `storage/migrations/last-error.json`, efeito colateral conhecido de `admin_view_action_test`) |
| Resultado do coordenador (consolidado) | lint 217/217, tests 131/131, PHPStan *not installed (skipped)*, Pest *not installed (skipped)*, `RESULT: ALL OK` |
| Execução própria do QA | os 131 `tests/*.php` rodados **um a um** na cópia (PHP 8.3.6 CLI, root, Node 22 presente, `pdo_sqlite`/`pdo_mysql`/`posix`/`sodium`/`zip`, `runuser`, `/usr/sbin/mariadbd` 10.11.14). Saídas por teste em `agents/qa/runs/out/*.out`, resumo em `agents/qa/runs/per_test.txt` |

Vocabulário (usado de forma estrita):
- **PASS** — executado por mim, rc=0 e nenhuma linha `FAIL`/`Fatal`.
- **FAIL** — executado e falhou.
- **SKIP** — executado, mas o teste (ou parte dele) declarou que não rodou (ambiente ausente). SKIP **não** é PASS.
- **BLOCKED** — não pode ser executado por decisão/governança (ex.: implementação não autorizada) ou dependência inexistente.
- **NOT RUN** — poderia ser executado, mas ainda não foi.

> **Divergência a registrar.** O coordenador informou que `tests/v170_update_engine_mariadb_test.php` dá SKIP no sandbox. Na minha execução isolada ele **rodou** (o fixture acha `/usr/sbin/mariadbd`, fora do `PATH`) contra **MariaDB 10.11.14** e deu 22 verificações, 0 skipped, 0 falhas. Isso é PASS **em 10.11.14**, não em 11.8: a versão de produção (11.8) continua **NOT RUN** para a árvore consolidada (§2, L3). A diferença provavelmente vem do ambiente/usuário da execução do coordenador (o teste exige root); conferir antes de citar qualquer um dos dois resultados.

## 1. Inventário dos testes (`tests/*.php`, 131 arquivos)

Gerado a partir dos arquivos (`ls tests/*.php`, `grep` por `sqlite`, `node`, `runuser`, `posix_mkfifo`, `mariadbd`, `exec/proc_open`) e da comparação byte a byte com as árvores `merge/rev5`, `merge/ovn`, `merge/r2` e `merge/b25` para atribuir a área. "Legacy core" = arquivo idêntico à rev5.

Resumo por área:

| Área | Qtde | Arquivos |
|---|---|---|
| Update Engine | 6 | `v161_update_apply_regression_test` (MOD), `v161_update_rollback_test`, `v170_update_engine_hardening_test` (NEW), `v170_update_engine_mariadb_test` (NEW), `v140pl6_update_signing_test`, `admin_view_action_test` (MOD, compartilhado: +6 stubs) |
| B25 executor | 3 | `b25_compound_trigger_splitter_test` (NEW), `v170_migration_admin_commands_test` (NEW), `v161_migration_sql_splitter_test` (MOD; contagem fixa "23 migration files" na linha 156) |
| Overnight | 3 PHP + 3 JS | `ovn_dispatch_reliability_test`, `ovn_loading_undo_test`, `ovn_totp_failure_reset_test` (NEW); `tests/js/ovn_loading_scan_confirm.js`, `ovn_print_docs_refusal.js`, `ovn_shipment_form_once.js` (executados por `ovn_dispatch_reliability_test` via Node) |
| Legacy core | 119 | demais (inclui `admin_migration_contract_test` e `v161_migration_journal_test`, adjacentes ao executor/UE, sem alteração) |

Observações de dependência (do código dos testes):
- **MariaDB real:** só `v170_update_engine_mariadb_test` (sobe `mariadbd` descartável em 127.0.0.1; exige `mariadb-install-db`, `pdo_mysql` e **root** por causa do login root por socket). Sem servidor imprime `SKIP` e sai com 0. `v161_migration_journal_test` contém um DSN `mysql:` fictício, **não** usa banco.
- **SQLite descartável (`pdo_sqlite`):** os marcados abaixo; nenhum deles exercita triggers MariaDB (o trigger `history_no_update` não existe no SQLite).
- **Node (JS runtime):** `ovn_dispatch_reliability_test`, `v130pl1_scan_js_runtime_test`, `v127pl23_accessibility_test`, `v130pl2_dock_improvements_test`, `v140pl4_references_test`. Sem `node`, os dois primeiros e o último imprimem `SKIP`; **`v130pl2_dock_improvements_test` pula a checagem JS em silêncio** (sem linha SKIP).
- **runuser (root→nobody):** `v161_update_apply_regression_test`, `v161_update_rollback_test` — sem `runuser`, cenários de permissão saem como SKIP.
- **posix_mkfifo / SIGKILL:** `v170_update_engine_hardening_test` (cenários `killed_in_*`).
- O runner (`bin/run-tests.php`) considera aprovado todo teste com rc=0 e sem linha `FAIL`/`Fatal` — **um teste que imprime só SKIP conta como "ok"** — e repete uma vez um teste que falhou.

Coluna "QA (cópia)": resultado da minha execução individual. "Última linha" = última linha da saída real.

| # | Arquivo | Área | Dependências | QA (cópia) | Última linha da saída |
|---|---|---|---|---|---|
| 1 | `address_migration_idempotency_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS second migration routine execution changes zero rows and writes no additional history |
| 2 | `address_normalization_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS customer save and CSV import use the shared normalizer |
| 3 | `admin_migration_contract_test.php` | Legacy core (migrações; adjacente UE) | só PHP (estático/unit) | PASS | PASS migration SQL statements match the updater splitter |
| 4 | `admin_permissions_effective_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS operator_exception |
| 5 | `admin_session_revocation_test.php` | Legacy core | só PHP (subprocesso) | PASS | 8/8 session revocation checks passed |
| 6 | `admin_settings_cache_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS settings cache updates immediately after save_setting |
| 7 | `admin_view_action_test.php` | Update Engine (compartilhado; +6 stubs UE) | só PHP (subprocesso) | PASS | 49/49 administration view/action checks passed |
| 8 | `alpha2_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS blank carrier no PDF line |
| 9 | `alpha3_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS 26 alpha3 static checks |
| 10 | `alpha4_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS 46 alpha4 static checks |
| 11 | `alpha5_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | 35 passed, 0 failed |
| 12 | `alpha6_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | 21 passed, 0 failed |
| 13 | `b25_compound_trigger_splitter_test.php` | B25 executor | só PHP (estático/unit) | PASS | compound trigger splitter: all checks passed |
| 14 | `client_ip_test.php` | Legacy core | só PHP (estático/unit) | PASS | 8 tests, 0 failures |
| 15 | `cmr_v122_regression_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS: all regression checks |
| 16 | `csp_inline_handlers_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS no inline event attributes or javascript: in required PHP sources |
| 17 | `dashboard_translations_test.php` | Legacy core | só PHP (estático/unit) | PASS | OK nl 20 dashboard/login/role keys |
| 18 | `export_permission_override_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS individual allowed=1 override grants export while role default is denied |
| 19 | `export_permissions_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS migration 017 inserts deny rows for every non-admin role idempotently |
| 20 | `final_visual_test.php` | Legacy core | só PHP (estático/unit) | PASS | 19 visual static checks, 0 failures. |
| 21 | `installer_view_smoke_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS public installer removed and missing-config bootstrap fails closed |
| 22 | `lang_keys_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS: EN/PT/NL have identical key sets; all 943 literal translation keys used in app/ and  |
| 23 | `loading_cell_wrapper_pl2_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS mobile load button gets full row |
| 24 | `loading_dashboard_v123_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS all loading/dashboard/CMR checks |
| 25 | `login_throttle_unit_test.php` | Legacy core | só PHP (estático/unit) | PASS | OK 15-minute block starts at threshold-crossing attempt |
| 26 | `ovn_dispatch_reliability_test.php` | Overnight | SQLite descartável; Node (JS runtime) | PASS | PASS JS: real PDF shows "done" |
| 27 | `ovn_loading_undo_test.php` | Overnight | SQLite descartável | PASS | ovn loading undo: all checks passed |
| 28 | `ovn_totp_failure_reset_test.php` | Overnight | só PHP (subprocesso) | PASS | PASS no 2FA: password sign-in still clears failures |
| 29 | `pl120_1_customer_id_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS unmatched customer lookup returns NULL, never empty string |
| 30 | `pl120_2_refs_uppercase_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS mb_strtoupper keeps digits/punctuation and uppercases accents |
| 31 | `pl2_cache_busting_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS: filemtime cache busting, no fixed numeric versions, and all required entry points us |
| 32 | `pl2_render_assets_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS: page_header/page_footer executed; font preload URL matches CSS without a query strin |
| 33 | `pl2_view_render_test.php` | Legacy core | só PHP (subprocesso) | PASS | 8/8 view renders passed |
| 34 | `pl2_visual_test.php` | Legacy core | só PHP (estático/unit) | PASS | 13 PL2 visual checks, 0 failures. |
| 35 | `pl3_regression_test.php` | Legacy core | só PHP (estático/unit) | PASS | 12 checks, 0 failures |
| 36 | `pl4_topbar_render_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS: page_header/page_footer executed; topbar kbd absent; global search present; HTML sav |
| 37 | `pl5_pdf_missing_sh_test.php` | Legacy core | só PHP (subprocesso) | PASS | PASS labels PDF missing SH returns translated 404 without throwing |
| 38 | `pl5_security_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | 28 checks, 0 failed |
| 39 | `pl6_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | 17 checks, 0 failed |
| 40 | `pl6_view_render_test.php` | Legacy core | só PHP (subprocesso) | PASS | 7/7 view renders passed |
| 41 | `pl7_static_test.php` | Legacy core | só PHP (estático/unit) | PASS | 14 checks, 0 failed |
| 42 | `settings_svg_sanitization_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS existing SVG logos still served sandboxed |
| 43 | `shipments_pagination_v124_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS no table cells use display:flex |
| 44 | `shipments_schema_columns_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS every INSERT/UPDATE shipments column exists in schema + migrations |
| 45 | `totp_crypto_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS sodium secretbox round-trip, 32-byte key, directory 0700, key file 0600 |
| 46 | `totp_login_flow_test.php` | Legacy core | só PHP (subprocesso) | PASS | PASS login flow: password gate, TOTP success, trusted cookie, cross-user/expired cookie re |
| 47 | `totp_migration_runner_test.php` | Legacy core | só PHP (subprocesso) | PASS | PASS migration runner contract: 015 applied, 014 unchanged, idempotent SQL clauses present |
| 48 | `totp_rfc6238_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS RFC 6238 SHA-1 vectors (6 digits), ±1 window, anti-replay, 20-byte Base32 secret |
| 49 | `totp_static_security_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS TOTP static security contract 19/19 |
| 50 | `totp_view_render_test.php` | Legacy core | só PHP (subprocesso) | PASS | PASS TOTP login_form view rendered\nPASS TOTP login view rendered\nPASS TOTP disabled view |
| 51 | `v125_customer_and_layout_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS shipment action hover does not change geometry or stacking |
| 52 | `v125_history_events_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS nl translation: history_loading_registered |
| 53 | `v125_migration_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS PATCH contains the read-only company preview query |
| 54 | `v125_responsibility_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS direct correction request reports the loaded-specific message |
| 55 | `v126_customer_verification_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS recorded customer columns are guarded independently |
| 56 | `v126_migration_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS migration contains no destructive DDL |
| 57 | `v126_page_setup_changelog_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS No inline scripts or event attributes added to new views |
| 58 | `v126pl1_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS No CMR PDF generator or shipment snapshot implementation touched by patch logic |
| 59 | `v126pl2_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS fnControl 1.2.6-pl3 contract |
| 60 | `v126pl3_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS fnControl 1.2.6-pl3 contract |
| 61 | `v126pl3_customer_street_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS different street retains the typed house number |
| 62 | `v126pl4_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS fnControl 1.2.6-pl4 contract |
| 63 | `v126pl4_customer_no_result_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS OSM valid no-result is not logged; malformed JSON is logged as technical failure |
| 64 | `v126pl5_protected_user_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS direct user-dialog request is also blocked server-side |
| 65 | `v126pl6_osm_failure_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS OSM 429 logs HTTP reason without response body, pauses for 10 minutes and suppresses  |
| 66 | `v126pl6_party_audit_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS customer #42 audit stores exact reversible before/after values for all seven required |
| 67 | `v126pl6_party_history_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS history timeline renders all customer and carrier fields |
| 68 | `v127_customer_normalization_test.php` | Legacy core | só PHP (estático/unit) | PASS | v1.2.7 customer normalization: PASS (16 production cases + idempotence + all 4 identity pa |
| 69 | `v127_customer_review_fixes_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS migration grants review/merge only from admin.settings for roles and users |
| 70 | `v127_stage1_contract_test.php` | Legacy core | só PHP (estático/unit) | PASS | v1.2.7 stage 1 migration/settings/customers/CMR contract: PASS |
| 71 | `v127pl10_mobile_review_nav_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS no customers-review entry in sidebar or mobile more menu (lives in Customers) |
| 72 | `v127pl11_osm_guard_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS review view hides Apply for non-applicable types and translates type labels |
| 73 | `v127pl12_verify_hardening_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS select-all has indeterminate state |
| 74 | `v127pl13_vies_units_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS split still recognises ranges |
| 75 | `v127pl14_review_fixes_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS different postcode + different city (invalid typed postcode) still suggested |
| 76 | `v127pl15_city_rule_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS nl translations for city_mismatch use {city} |
| 77 | `v127pl16_verified_at_integration_test.php` | Legacy core | SQLite descartável | PASS | PASS apply 8 (no flags): street updated and verified_at set |
| 78 | `v127pl18_numbers_supersede_test.php` | Legacy core | SQLite descartável | PASS | PASS reopened item: suggested_value refreshed and created_at renewed |
| 79 | `v127pl1_db_column_exists_test.php` | Legacy core | SQLite descartável | PASS | 7/7 db_column_exists checks passed |
| 80 | `v127pl20_queue_findings_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS "5 Chanturia": the C of the street name is not read as a house letter (correction sti |
| 81 | `v127pl21_changelog_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS texts shown in the user language (pt) |
| 82 | `v127pl21_translation_placeholders_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS shipment page confirmation passes sh/customer/pallets by name |
| 83 | `v127pl22_privacy_updates_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS config.sample.php documents the optional update key |
| 84 | `v127pl22_security_integration_test.php` | Legacy core | SQLite descartável | PASS | PASS settings page has the admin 2FA switch |
| 85 | `v127pl23_accessibility_test.php` | Legacy core | Node (JS runtime) | PASS | PASS app.js parses |
| 86 | `v127pl24_required_hint_layout_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS hint goes after a leading heading |
| 87 | `v127pl25_calibration_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS nl has the calibration texts |
| 88 | `v127pl25_visual_texts_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS tablet shows 2 columns on the dashboard |
| 89 | `v127pl2_customers_columns_test.php` | Legacy core | só PHP (estático/unit) | PASS | 6/6 customer column checks passed |
| 90 | `v127pl3_customers_toolbar_test.php` | Legacy core | só PHP (estático/unit) | PASS | 6/6 toolbar checks passed |
| 91 | `v127pl4_table_alignment_test.php` | Legacy core | só PHP (estático/unit) | PASS | 7/7 alignment checks passed |
| 92 | `v127pl5_actions_column_test.php` | Legacy core | só PHP (estático/unit) | PASS | 7/7 actions checks passed |
| 93 | `v127pl6_actions_title_right_test.php` | Legacy core | só PHP (estático/unit) | PASS | 3/3 checks passed |
| 94 | `v127pl7_customer_quality_stage2_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS CSRF uses _csrf |
| 95 | `v127pl7_customer_review_render_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS customer review page renders toolbar, queue table and external assets |
| 96 | `v127pl8_csv_and_permissions_test.php` | Legacy core | só PHP (estático/unit) | PASS | 13 assertions, 0 failures |
| 97 | `v127pl9_route_view_files_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS old customer-review.php removed |
| 98 | `v130pl10_totp_recheck_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS totp.key: stat cache cleared before the final symlink/file check; both symlink checks |
| 99 | `v130pl11_no_company_data_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS CMR positions file still shipped (used by migrations) |
| 100 | `v130pl1_scan_integration_test.php` | Legacy core | SQLite descartável | PASS | PASS nl has the scan texts |
| 101 | `v130pl1_scan_js_runtime_test.php` | Legacy core | Node (JS runtime) | PASS | PASS other user's item is not sent |
| 102 | `v130pl2_dock_improvements_test.php` | Legacy core | Node (JS runtime) | PASS | PASS nl has all pl2 texts |
| 103 | `v130pl3_loading_flow_test.php` | Legacy core | SQLite descartável | PASS | PASS nl has the pl3 texts |
| 104 | `v130pl3_mark_loaded_rule_test.php` | Legacy core | SQLite descartável | PASS | PASS all scanned: loads without the extra confirmation and without the extra history line |
| 105 | `v130pl5_design_pass_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS What's new describes the Start button, not the old Scan pallets link |
| 106 | `v130pl6_carrier_address_test.php` | Legacy core | SQLite descartável | PASS | PASS nl has the carrier address texts |
| 107 | `v130pl6_carrier_csv_import_test.php` | Legacy core | SQLite descartável | PASS | PASS malformed row stops the import |
| 108 | `v130pl7_layout_admin_review_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS pl7 CSS block comes after pl5 |
| 109 | `v130pl8_phpstan_level_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS phpstan.neon level is at least 4 |
| 110 | `v130pl9_history_scalar_changes_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS empty values add nothing |
| 111 | `v140pl1_installer_test.php` | Legacy core | SQLite descartável | PASS (com 1 SKIP interno) | PASS all installer and wizard texts exist in en/pt/nl (90 keys) |
| 112 | `v140pl1_setup_wizard_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS wizard CSS present |
| 113 | `v140pl2_licenses_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS no pending license note left |
| 114 | `v140pl3_font_settings_layout_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS nl: session note states the 1-24 hour range |
| 115 | `v140pl4_references_test.php` | Legacy core | SQLite descartável; Node (JS runtime) | PASS | PASS texts in en/pt/nl |
| 116 | `v140pl5_product_name_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS nl: explanation that only the creator changes it |
| 117 | `v140pl6_license_test.php` | Legacy core | SQLite descartável | PASS | PASS texts in en/pt/nl |
| 118 | `v140pl6_update_signing_test.php` | Update Engine | só PHP (subprocesso) | PASS | PASS CLI keygen refuses to overwrite an existing key |
| 119 | `v141_tests_keep_secrets_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS the test runner snapshots storage/secrets and puts back anything a test changed |
| 120 | `v150_license_online_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS pt has the online licence texts |
| 121 | `v160_license_page_test.php` | Legacy core | só PHP (estático/unit) | PASS | PASS licence page styles exist |
| 122 | `v161_migration_journal_test.php` | Legacy core (migrações; adjacente UE) | só PHP (estático/unit) | PASS | migration journal: all checks passed |
| 123 | `v161_migration_sql_splitter_test.php` | B25 executor (ajustado; contagem 23 fixa) | só PHP (subprocesso) | PASS | sql splitter: all checks passed |
| 124 | `v161_update_apply_regression_test.php` | Update Engine | runuser (root→nobody) | PASS | update_apply regression: 29 scenarios, 0 skipped, 0 failed checks |
| 125 | `v161_update_rollback_test.php` | Update Engine | runuser (root→nobody) | PASS | update rollback: 37 scenarios, 0 skipped, 0 failed checks |
| 126 | `v170_dm1_theme_tokens_test.php` | Legacy core | só PHP (estático/unit) | PASS | DM-1 theme tokens: all checks passed |
| 127 | `v170_dm2_dark_theme_test.php` | Legacy core | só PHP (estático/unit) | PASS | DM-2 dark theme: all checks passed |
| 128 | `v170_migration_admin_commands_test.php` | B25 executor | só PHP (estático/unit) | PASS | migration admin commands: all checks passed |
| 129 | `v170_update_engine_hardening_test.php` | Update Engine | SQLite (fixture); posix_mkfifo; SIGKILL | PASS | update engine hardening: 165 checks, 0 skipped, 0 failed |
| 130 | `v170_update_engine_mariadb_test.php` | Update Engine | MariaDB real (mariadbd+mariadb-install-db, root, pdo_mysql) | PASS | update engine mariadb: 22 checks, 0 skipped, 0 failed |
| 131 | `version_sequence_test.php` | Legacy core | só PHP (estático/unit) | PASS | OK 1.2.5 > 1.2.4-pl2 |


Totais da execução do QA: **131 PASS, 0 FAIL**; 1 SKIP interno (`v140pl1_installer_test`: "unreadable data migration file (running as root: read permission cannot be removed)" — aquele sub-caso é SKIP, não PASS). `v170_update_engine_mariadb_test` = PASS **em MariaDB 10.11.14** (ver §0). Mais lentos: `v127pl13_vies_units_test` 23 s, `v127pl18_numbers_supersede_test` 18 s, `v127pl12_verify_hardening_test` 17 s, `v170_update_engine_mariadb_test` 12 s (timeout do runner: 120 s).

## 2. Níveis de QA automatizado

| Nível | O quê | Onde | Estado na árvore consolidada |
|---|---|---|---|
| L0 | `php -l` em `app/`, `public/`, `bin/`, `tests/`, `lang/`, `config.sample.php` | sandbox, PHP 8.3 | **PASS** 217/217 (coordenador; o runner não foi repetido por mim) |
| L1 | suíte completa `php bin/run-tests.php` (SQLite descartável, Node, subprocessos) | sandbox, PHP 8.3.6 | **PASS** 131/131 (coordenador) · **PASS** 131/131 individualmente na cópia (QA), com 1 SKIP interno |
| L2 | PHPStan nível 4 (`phpstan.neon`, sem baseline/ignore) + Pest | WSL do FNB-GAMINGPC | **NOT RUN** (ferramentas não instaladas no sandbox; o runner mostra "skipped") |
| L3 | MariaDB 11.8 real + PHP 8.3 | WSL do FNB-GAMINGPC, servidor descartável | **NOT RUN** para a árvore consolidada (UE: 22/22 em 11.8.6 + PHP 8.3.37 existe só para o código da rodada 2; executor/B25: **nunca** executado em servidor real) |

### L0 — lint
- Comando: `php bin/run-tests.php` (linha `lint:`). Critério: `N/N ok`, sem `LINT FAIL`.
- Esperado: 217 arquivos. Se o número mudar sem novo arquivo PHP, investigar.

### L1 — suíte completa (sandbox)
- Comando: `composer test` ≡ `php bin/run-tests.php`, como **root** (para `runuser` e o teste MariaDB) e com `node` no `PATH`.
- Critério de aceite do QA (mais estrito que o runner):
  1. `RESULT: ALL OK` **e**
  2. para cada teste, rodar também isoladamente e coletar `grep -E '^SKIP'` — todo SKIP é listado no relatório como SKIP, nunca como PASS (o runner o conta como "ok");
  3. registrar se algum teste precisou da repetição automática (o runner não informa; rodar isoladamente uma 2ª vez detecta instabilidade);
  4. restaurar `storage/migrations/last-error.json` depois da suíte (efeito colateral conhecido) antes de gerar manifestos/ZIP.
- Linha de base consolidada esperada: lint 217, tests 131, os contadores internos: hardening 165/0/0, apply 29/0/0, rollback 37/0/0, `admin_view_action` 49/49, b25 splitter "all checks passed" (176 no relatório), admin commands (88), v161 splitter (185), ovn undo (27), ovn dispatch (87), ovn totp (6).

### L2 — PHPStan nível 4 (+ Pest)
- **Onde:** só no WSL do FNB-GAMINGPC (nunca no `fnhost`). Base: o **ZIP consolidado** (o script `update_engine/run_phpstan_wsl.sh` aponta para o ZIP da rodada 2 e o SHA `2e348c8f…`; precisa de uma cópia ajustada com o caminho/SHA do ZIP consolidado — não alterar o original).
- Comandos: `composer install` (só o `require-dev` declarado) → `php8.3 vendor/bin/phpstan analyse --no-progress --memory-limit=1G --error-format=table` → `sudo php8.3 bin/run-tests.php` (agora o runner executa PHPStan e Pest de verdade).
- **Achados pré-existentes conhecidos (2):** `app/core/license_online.php:130` e `app/core/sql_statements.php` (era `:90` na rodada 2; a linha mudou porque o B25 executor levou o arquivo de 241 para 820 linhas — reconfirmar a linha e a mensagem).
- Critério: exatamente esses 2 achados → registrar como "FAIL pré-existente, conhecido" (não PASS); **qualquer achado novo**, em especial em `sql_statements.php` (parser novo), `system_updates.php`, `documents.php`, `shipments.php`, `helpers.php`, `scanning.php` → FAIL a corrigir no código (CLAUDE.md §8: sem baseline, sem `ignoreErrors`).
- Pest: registrar separadamente (instalado? quantos testes? resultado). Hoje: NOT RUN.
- `tests/v130pl8_phpstan_level_test.php` (PASS) só confere que `phpstan.neon` tem `level >= 4`; **não** executa o PHPStan.

### L3 — MariaDB 11.8 real + PHP 8.3
Ambiente: WSL do FNB-GAMINGPC, `mariadbd`/`mariadb-install-db` 11.8.x e `/usr/bin/php8.3` explícitos, servidor descartável em 127.0.0.1 com datadir temporário, removido no fim. Nunca `fnhost`, nunca produção. Primeira linha de cada evidência: `SELECT VERSION()` e `php -v`.

**L3-UE (existe teste):**

| ID | Verificação | Como | Estado |
|---|---|---|---|
| L3-UE-01 | `v170_update_engine_mariadb_test` na árvore **consolidada** com 11.8 + PHP 8.3 | `sudo php8.3 tests/v170_update_engine_mariadb_test.php` (root obrigatório; como usuário comum falha com `Access denied`, limitação do teste) | NOT RUN (11.8) — evidência anterior 22/22 é da rodada 2; a consolidada mudou `sql_statements.php`, que o fixture copia e usa |
| L3-UE-02 | Linha `INFO` mostra 11.8.x e 22 checks, 0 skipped, 0 failed | ler a saída | NOT RUN |
| L3-UE-03 | Suíte completa como root no mesmo ambiente (L1 + L2 juntos) | `sudo php8.3 bin/run-tests.php` | NOT RUN |

**L3-B25 (propostas; não existe teste ainda).** O trigger composto do executor B25 **nunca foi criado num servidor real**. A migração 023 **não está aprovada** (versão de `overnight/b25_proposta/023_history_ip_retention.sql` foi recusada pelo Felipe, Opção A) e **não está** na árvore. Por isso todas as verificações abaixo usam **somente fixture de teste** (o texto do trigger que já está em `tests/b25_compound_trigger_splitter_test.php`, Parte 4), num banco descartável — nunca um arquivo em `sql/migrations/`.

| ID | Objetivo | Setup | Passos | Resultado esperado | Estado |
|---|---|---|---|---|---|
| L3-B25-01 | Servidor e schema reais | datadir temporário; `CREATE DATABASE fnctrl_qa_* CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci` | instalar `sql/schema.sql` + 001–022 com o `run_pending_migrations()` real | `SELECT VERSION()` = 11.8.x; `SHOW TRIGGERS` mostra `history_no_update` e `history_no_delete` (forma de uma instrução, `schema.sql:82-83`) | NOT RUN |
| L3-B25-02 | Executor gera texto aceito pelo servidor | fixture da Parte 4 | `sql_split()`/executor real → exatamente 1 `MigrationStatement`; `PDO::exec()` dessa instrução, em cada `sql_mode` usado no teste (`''`, `NO_BACKSLASH_ESCAPES`, `STRICT_TRANS_TABLES,NO_BACKSLASH_ESCAPES`, `ANSI_QUOTES`) e no `sql_mode` padrão do 11.8 | servidor aceita sem erro; `SHOW CREATE TRIGGER history_no_update` devolve o corpo `BEGIN … END` idêntico ao texto enviado; `information_schema.TRIGGERS` com `BEFORE`/`UPDATE`/`history` | NOT RUN |
| L3-B25-03 | Idempotência | após 02 | executar o mesmo `CREATE OR REPLACE TRIGGER` 2× | sem erro; um único trigger | NOT RUN |
| L3-B25-04 | **SIGNAL em UPDATE proibido** | linhas em `history` inseridas com `ts` recente e com `ts` de 100 dias (INSERT continua permitido) | UPDATE de: `ip_address=NULL` em linha recente; `user_login`/`event_type`/`sh`/`ts`/`revision`/`source`/`new_value` em linha antiga; `ip_address` para outro IP não nulo; `details` para texto arbitrário | cada um falha com `SQLSTATE 45000` e `history is append-only`; linha inalterada (comparar todas as colunas) | NOT RUN |
| L3-B25-05 | DELETE continua recusado | idem | `DELETE FROM history WHERE id=…` | `45000` (trigger `history_no_delete` intacto) | NOT RUN |
| L3-B25-06 | **Caminho permitido da limpeza de IP** | linhas com `ts` < 90 dias atrás, `ip_address` preenchido e `details` com `…; IP=1.2.3.4` / `IP=2001:db8::1` | (a) `UPDATE … SET ip_address=NULL`; (b) `UPDATE … SET details=<history_strip_ip(details)>`; (c) chamar o `history_ip_cleanup()` real com o PDO do banco descartável | (a),(b) aceitos; (c) limpa todas as linhas antigas, mantém as recentes e **não** grava `[fnControl][history_ip_cleanup]` no `error_log` | NOT RUN |
| L3-B25-07 | **Paridade PHP × SQL** (ponto obrigatório do relatório B25 §5.4) | tabela de casos de `details`: IP no fim/início/meio, vários IPs, `,` e `;`, tab/`\n`/`\r` à volta, IPv6 compactado, **`ip=` minúsculo**, acentos/emoji | para cada caso, comparar `history_strip_ip()` (PHP `trim` + `\s`) com `SELECT TRIM(REGEXP_REPLACE(…,'[;,]?[[:space:]]*IP=[0-9A-Fa-f:.]+',''))` no 11.8 com a collation do banco | resultados idênticos; cada divergência vira um UPDATE recusado pelo trigger (limpeza falha e é só logada). Atenção: `TRIM()` do SQL remove só espaços; `REGEXP` com collation `_ci` pode ser case-insensitive | NOT RUN |
| L3-B25-08 | Log da falha (B25 overnight) | banco com o trigger **original** de `schema.sql` | chamar `history_ip_cleanup()` com uma linha antiga com IP | exceção não propaga; `error_log` recebe `[fnControl][history_ip_cleanup] PDOException: …` | NOT RUN |
| L3-B25-09 | Privilégios e binlog | usuário com `ALL` só no banco (perfil CloudPanel); variante com `log_bin` ligado | criar o trigger com esse usuário; com binlog, com e sem `log_bin_trust_function_creators` | registrar o comportamento real (sem `SUPER`, com binlog, pode exigir a variável) | NOT RUN |
| L3-B25-10 | Instalação nova | banco vazio | `schema.sql` → fixture | trigger final é o do fixture; comportamento de 04–06 igual | NOT RUN |
| L3-B25-11 | Executor recusa no servidor o que recusa no splitter | — | nenhuma instrução recusada (`GRANT`, `FLUSH`, trigger fora da gramática) chega ao `exec()` | verificar pelo log de consultas do servidor descartável (`general_log` no datadir temporário) que nada foi enviado | NOT RUN |

Quando (e se) a 023 for aprovada e integrada, repetir 02–10 contra o **arquivo real** e ajustar `v161_migration_sql_splitter_test.php:156` (23 → 24) e a cobertura de colunas da Parte 4 contra o arquivo, conforme o relatório B25.

## 3. QA manual / navegador (CLAUDE.md §6: desktop **e** celular)

Ambiente: instalação de desenvolvimento descartável da árvore consolidada (WSL do FNB-GAMINGPC, PHP 8.3 + MariaDB 11.8, servidor PHP real), **nunca** produção nem `fnhost`. Usuários: um **admin** e um **operador** sem papel admin. Viewports: **D** = desktop 1280×800; **M** = celular 390×844 (e um teste com leitor de QR/câmera real para os itens de leitura). Em cada linha, além do resultado funcional, conferir: sem rolagem horizontal, sem sobreposição/corte de texto, botões alcançáveis, foco visível, textos traduzidos em EN/PT/NL (trocar idioma ao menos uma vez por tela alterada). Evidência: captura D e M por linha.

Nenhuma destas verificações foi feita: a auditoria noturna declarou "sem navegador" (RELATÓRIO overnight, linha 34) e o UE só foi conferido por renderização de harness (relatório UE §5.3).

### 3.1 Mudanças noturnas visíveis ao usuário

| ID | Área | Pré-condição | Passos | Resultado esperado | Estado |
|---|---|---|---|---|---|
| M-OVN-01 | B01 leitura por câmera | envio com SH hifenizado (`NL2611-0001`), etiquetas impressas | abrir Leitura do carregamento; ler o QR `…-P01.TOKEN` com a câmera; ler um QR de outro envio; ler QR com token alterado | 1º aceito como câmera; 2º "palete de outro envio"; 3º recusado. SH legado sem hífen continua funcionando | NOT RUN (D) / NOT RUN (M) |
| M-OVN-02 | B02 cancelado: detalhe | envio com `cmr_status=Cancelled` | abrir Detalhe | botões de imprimir CMR/etiquetas **ocultos** | NOT RUN (D) / NOT RUN (M) |
| M-OVN-03 | B02 cancelado: impressão direta | idem | abrir `?p=print-docs` do SH; abrir diretamente a URL do PDF do CMR e das etiquetas; tentar reimprimir pela lista de envios | página de impressão volta ao detalhe com `err_print_cancelled`; PDF responde **409** com texto traduzido (não 500 genérico); lista recusa; **nenhum** evento de impressão no histórico | NOT RUN (D) / NOT RUN (M) |
| M-OVN-04 | B03 2FA | usuário com 2FA | senha certa + 4 códigos errados; senha de novo; mais códigos errados | o bloqueio **não** é zerado pela senha; zera só após login completo | NOT RUN (D) / NOT RUN (M) |
| M-OVN-05 | B04 paletes reativados | envio 5 paletes, todos lidos | corrigir para 3, depois para 5; abrir Leitura e Detalhe | P04/P05 aparecem **não lidos**; contador 3/5; confirmar exige "incompleto" | NOT RUN (D) / NOT RUN (M) |
| M-OVN-06 | B05 SH no CMR | SHs `NL123456`, `TEST01`, `AB12` | gerar o PDF do CMR | `NL123456` → sem o "NL" (pré-impresso); `TEST01` e `AB12` impressos completos | NOT RUN (D) |
| M-OVN-07 | B06 mensagens de erro | provocar erro de banco num dev descartável (ex.: parar o MariaDB) | salvar envio / confirmar carregamento | texto genérico traduzido com referência de 8 caracteres; nenhum SQL/stack na tela; referência aparece no log | NOT RUN (D) / NOT RUN (M) |
| M-OVN-08 | B06 limites | — | transportadora 151, placa 41, observações 501 caracteres no carregamento (página de leitura e formulário legado) | recusado com mensagem traduzida antes de gravar | NOT RUN (D) / NOT RUN (M) |
| M-OVN-09 | B07 fila + sessão expirada | Leitura aberta | expirar/revogar a sessão; ler um palete | item **fica** na fila; pede novo login; após login, é enviado | NOT RUN (M) |
| M-OVN-10 | B08 horário | Leitura aberta há >10 min | confirmar carregamento | horário gravado = momento da confirmação (Amsterdã), não da abertura | NOT RUN (D) / NOT RUN (M) |
| M-OVN-11 | B09 confirmação | rede lenta (throttling) com leituras na fila | tocar Confirmar 2× rápido | espera a fila (até ~15 s); botão desabilitado; **uma** confirmação; se a fila não esvaziar, avisa e não confirma | NOT RUN (M) |
| M-OVN-12 | B10 página de impressão | envio cancelado e envio normal | abrir impressão de cada | cancelado: mensagem curta, **sem** diálogo de impressão e sem registro; normal: PDF imprime e registra após carregar | NOT RUN (D) / NOT RUN (M) |
| M-OVN-13 | B11 Configurações | admin | prefixo SH `nl`, `ABCDE`, `NL`; janela de reimpressão `0` | minúsculo/5 letras e 0 dias recusados sem salvar nada; `NL` aceito | NOT RUN (D) / NOT RUN (M) |
| M-OVN-14 | B12 Amazon | Novo CMR | destinatários "Hamza Logistics", "Ramzi GmbH", "AMZN_EU", "AMZL Rotterdam", "Amazon EU" | Hamza/Ramzi: sem exigir PO; AMZN/AMZL/Amazon: exige PO e etiqueta Amazon | NOT RUN (D) / NOT RUN (M) |
| M-OVN-15 | B13 filtros | existe envio cancelado | filtros Pendente e Carregado na lista; exportar CSV | cancelados ausentes da lista e do CSV | NOT RUN (D) / NOT RUN (M) |
| M-OVN-16 | B14 histórico/detalhe | carregamento com paletes não lidos; leitura cancelada | abrir Histórico e Detalhe | rótulos traduzidos; lidos/total; coluna de origem (câmera/leitor/digitado) cabe no celular | NOT RUN (D) / NOT RUN (M) |
| M-OVN-17 | B15 troca de idioma | em detalhe de SH, em correção e em lista filtrada | trocar idioma (cabeçalho e menu móvel) | permanece na mesma página com SH/correção/filtros; correção não vira CMR novo; não reimprime (`auto` removido) | NOT RUN (D) / NOT RUN (M) |
| M-OVN-18 | B16 Criar CMR | formulário de página inteira | clicar Criar 2× rápido; usar "voltar" e criar outro | um único envio; sem "SH já existe"; botão liberado ao voltar | NOT RUN (D) / NOT RUN (M) |
| M-OVN-19 | B17 troca de senha | mesmo usuário logado em 2 navegadores | trocar a senha no 1º | 2º navegador perde a sessão; 1º continua; mensagens traduzidas | NOT RUN (D) / NOT RUN (M) |
| M-OVN-20 | B18 SH manual | sequência manual ativa | digitar SH no formato `PREFIXOAAMMMnnnn` | recusado com mensagem | NOT RUN (D) |
| M-OVN-21 | B19 correção após leitura (sem mudança — regressão) | envio com leitura iniciada | abrir correção e salvar | correção **continua permitida** (decisão de 05:14); nenhuma mudança de comportamento | NOT RUN (D) / NOT RUN (M) |
| M-OVN-22 | B22 país no quadro 4 | Configurações: "País do remetente" = `Nederland` | gerar CMR e ver a prévia em Novo CMR | quadro 4 mostra `Nederland` (não "The Netherlands" fixo) no PDF e na prévia | NOT RUN (D) / NOT RUN (M) |
| M-OVN-23 | B22 país vazio | país vazio | gerar CMR | quadro 4 sem país, sem texto residual nem desalinhamento | NOT RUN (D) |
| M-OVN-24 | B23 desfazer: visibilidade | envio Carregado; outro Cancelado | abrir Detalhe como operador; como admin; envio cancelado como admin | operador: **sem** botão; admin: botão e formulário (motivo, confirmação, CSRF); cancelado: sem botão | NOT RUN (D) / NOT RUN (M) |
| M-OVN-25 | B23 motivo 3–500 | admin, envio Carregado | motivo com 2 caracteres; 501; só espaços; 3 caracteres; 500 | 2/501/só espaços recusados (`err_undo_loading_reason`); 3 e 500 aceitos; formulário cabe no celular | NOT RUN (D) / NOT RUN (M) |
| M-OVN-26 | B23 efeito | após desfazer com sucesso | ver Detalhe, Leitura e Histórico | envio Pendente; leituras de **todos** os paletes zeradas; `loaded_recorded_by` limpo; histórico com `Loading reverted` + `Loading scan cancelled` e motivo | NOT RUN (D) / NOT RUN (M) |
| M-OVN-27 | B23 bypass | operador | POST forjado `action=revert` em `shipments` (com CSRF válido do operador) | recusado (`err_admin_undo_loading`); sem "undefined index" | NOT RUN (D) |
| M-OVN-28 | B25 log da limpeza de IP (não visual) | MariaDB 11.8 dev com o trigger original de `schema.sql` e uma linha `history` de >90 dias com IP | rodar `bin/fncontrol-housekeeping.php` | IP **não** é removido (trigger recusa) e o `error_log` do PHP mostra `[fnControl][history_ip_cleanup] …`; login não é bloqueado | NOT RUN |

### 3.2 Telas do Update Engine

| ID | Área | Pré-condição | Passos | Resultado esperado | Estado |
|---|---|---|---|---|---|
| M-UE-01 | system-update: acesso | operador sem `admin.updates` | abrir `?p=system-update` e `?p=update-database` | acesso negado | NOT RUN (D) / NOT RUN (M) |
| M-UE-02 | system-update: upload/validação | admin; pacote de teste assinado com a chave de teste | enviar ZIP; enviar não-ZIP; ZIP acima do limite | plano mostra versão/requires/migrações; erros traduzidos; aviso de pacote de teste | NOT RUN (D) / NOT RUN (M) |
| M-UE-03 | system-update: aplicar | plano válido | abrir diálogo; senha errada; sem marcar a confirmação; depois correto | senha errada → recusada e auditada (`denied`); sem confirmação → recusa; correto → `update_applied` com backup | NOT RUN (D) / NOT RUN (M) |
| M-UE-04 | system-update: plano trocado | dois uploads | validar A, trocar o ZIP da sessão por B e aplicar | `err_update_plan_changed` | NOT RUN (D) |
| M-UE-05 | system-update: Revert | atualização `applied` com migração | abrir diálogo Revert sem marcar `revert_schema_understand`; depois marcado | sem checkbox → recusado; com → arquivos/VERSION revertidos, banco não; checkbox e texto cabem no celular | NOT RUN (D) / NOT RUN (M) |
| M-UE-06 | system-update: estado não resolvido | `run-state.json` com fase `deploy` (cenário de teste num dev descartável) | abrir a página | seção "Atualização não resolvida" com fase e botão "Recuperar"; Revert/novo update recusados | NOT RUN (D) / NOT RUN (M) |
| M-UE-07 | system-update: recuperar | idem 06 | clicar Recuperar com senha | resultado `update_recover_result_*`; histórico `interrupted` + `recovered`/`rolled back` | NOT RUN (D) |
| M-UE-08 | system-update: `migration_failed` | estado `migration_failed` | abrir a página; tentar sair da manutenção | orientação (sem botão Recuperar); saída recusada com migrações pendentes | NOT RUN (D) / NOT RUN (M) |
| M-UE-09 | system-update: manutenção manual | flag do atualizador presente | ligar e desligar a manutenção manual | desligar a manual **não** apaga o flag do atualizador | NOT RUN (D) |
| M-UE-10 | system-update: histórico | histórico com `interrupted`, `recovered`, `resolved`, `maintenance_disabled` | ver "Atualizações recentes" | status corretos (nenhum cai em "Iniciada"); tabela sem rolagem horizontal no celular | NOT RUN (D) / NOT RUN (M) |
| M-UE-11 | update-database: estado | banco atualizado | abrir a página; "Criar backup agora" | cartão verde com resumo; backup criado e baixável | NOT RUN (D) / NOT RUN (M) |
| M-UE-12 | update-database: migrações | migração pendente de teste | abrir diálogo; botão confirmar antes/depois do checkbox | botão desabilitado até marcar; migração roda sob o lock; lista de aplicadas atualiza | NOT RUN (D) / NOT RUN (M) |
| M-UE-13 | update-database: bloqueio | `run-state.json` em `deploy` ou `rollback_incomplete` | tentar migrar | `err_update_state_unresolved` com a fase; nada roda | NOT RUN (D) |
| M-UE-14 | update-database: último erro | `last-error.json` presente | abrir a página | último erro exibido sem quebrar layout; some após migração bem-sucedida | NOT RUN (D) / NOT RUN (M) |

## 4. Plano de aceitação do Backup B+ (derivado só da rev3 §9 e §5)

Fonte: `update_engine/backup_triggers/ESPECIFICACAO_backup_B+_rev3.md` (não alterado). **Implementação não autorizada** (rev3, nota de governança): todos os itens abaixo estão **BLOCKED**. Isto é especificação de teste, não código. Observação: existe uma `ESPECIFICACAO_backup_B+_rev3.1.md` na mesma pasta; por instrução, este plano usa só a rev3 — conferir o `rev3_to_rev3.1.diff` antes de transformar o plano em testes.

### 4.1 Critérios de §9 → testes

| Critério §9 | Resumo | Testes que dão a evidência |
|---|---|---|
| C1 | Tupla inteira do trigger comparada na verificação contra o banco vivo (§4.2) **e** na restauração (§5.2) | BP-ND-06, -07, -08, -10; BP-DB-05c, -06, -07, -08; BP-LIVE-01 |
| C2 | Restauração real com cliente `mariadb`, usuário sem `SUPER`, MariaDB 10.11 e 11.8.6, PHP 8.3.37 | BP-DB-01…05; BP-ENV-01, -02 |
| C3 | Integridade referencial: definições iguais, zero órfãos, INSERT órfão recusado | BP-DB-05e |
| C4 | Append-only no banco restaurado (UPDATE/DELETE → 45000) | BP-DB-05d |
| C5 | D6: falha antes de criar o arquivo, sem conversão | BP-ND-11; BP-DB-11 |
| C6 | Consistência estrutural: (a)–(d) falham, (e) não; INCONCLUSIVE não conta | BP-ND-10; BP-DB-12a…12e |
| C7 | Sem privilégio TRIGGER o backup falha sem deixar arquivo | BP-DB-09 |
| C8 | H1 e H2 registradas como reproduzida/descartada | BP-H-01, -02, -03 |
| C9 | Regressão: `composer test` ALL OK, PHPStan nível 4 e Pest, com relato separado | BP-REG-01 |

### 4.2 Sem banco (§5.1, em `v170_update_engine_hardening_test.php`)

| ID | Critério | Setup (dump gerado pelo teste) | Esperado | MariaDB? | Estado |
|---|---|---|---|---|---|
| BP-ND-01 | §4.1.1 | sem cabeçalho `-- FNCTRL database dump format 2` | `update_verify_db_backup()` recusa com `err_db_backup_invalid` + motivo | Não | BLOCKED |
| BP-ND-02 | §4.1.2 | sem inventário / JSON inválido | recusa | Não | BLOCKED |
| BP-ND-03 | §4.1.1 | sem `-- FNCTRL dump complete` (gzip íntegro) | recusa | Não | BLOCKED |
| BP-ND-04 | §4.1.3 | bloco `-- Table` removido; ou nº de `INSERT` ≠ `rows` | recusa | Não | BLOCKED |
| BP-ND-05 | §4.1.4 | bloco `-- Trigger` removido | recusa | Não | BLOCKED |
| BP-ND-06 | C1, §4.1.4 | trigger com nome diferente | recusa | Não | BLOCKED |
| BP-ND-07 | C1, §4.1.4 | corpo alterado em 1 caractere | recusa (SHA diverge) | Não | BLOCKED |
| BP-ND-08 | C1, §4.1.4 | `sql_mode`, `collation_connection` ou `Database Collation` do bloco ≠ inventário (um por vez) | recusa em cada um | Não | BLOCKED |
| BP-ND-09 | §3.5/§4.2.6 | inventário sem BEFORE UPDATE ou sem BEFORE DELETE em `history` | recusa | Não | BLOCKED |
| BP-ND-10 | C6, C1, §3.7 | função pura de diff estrutural: impressões iguais; uma diferença de cada tipo (tabela +/−, motor, coluna, tipo, `GENERATION_EXPRESSION`, FK, cada campo da tupla do trigger isolado, collation do banco, view nova); só `AUTO_INCREMENT=n` diferente | iguais → lista vazia; cada diferença → exatamente a diferença esperada; `AUTO_INCREMENT` → iguais | Não | BLOCKED |
| BP-ND-11 | C5, D6 | listas de motores montadas pelo teste | `InnoDB` aceito (qualquer caixa); `MyISAM`, `Aria`, `MEMORY`, `CSV`, `ENGINE` nulo recusados com tabela e motor na mensagem | Não | BLOCKED |
| BP-ND-12 | controle | dump formato 2 correto | **aceito** (prova que o teste não recusa tudo) | Não | BLOCKED |

### 4.3 MariaDB real (§5.2, cenário `real_schema_restore` em `v170_update_engine_mariadb_test.php`)

| ID | Critério | Setup | Esperado | MariaDB? | Estado |
|---|---|---|---|---|---|
| BP-DB-01 | C2 | `sql/schema.sql` real + migrações do consolidado em banco descartável com charset/collation explícitos | instalação OK | Sim | BLOCKED |
| BP-DB-02 | C2 | dados reais: `shipments→pallets/shipment_refs`, `ref_type='crn'` (coluna gerada), `users→user_permissions/user_sessions`, `roles→role_permissions`, acentos, emoji, `'`, `\`, linhas em `history` | dados gravados | Sim | BLOCKED |
| BP-DB-03 | C2 | `migration_backup()` + `update_verify_db_backup()` reais, usuário com `ALL` no banco | dump formato 2 aceito | Sim | BLOCKED |
| BP-DB-04 | C2 | `gunzip -c … \| mariadb --default-character-set=utf8mb4` em banco vazio com charset/collation do inventário, usuário **sem** `SUPER` | restauração termina sem erro | Sim | BLOCKED |
| BP-DB-05a | C2 | tabelas | mesmos nomes; `SHOW CREATE TABLE` igual (sem `AUTO_INCREMENT=`); contagem, `CHECKSUM TABLE` e SHA-256 das linhas ordenadas pela PK iguais | Sim | BLOCKED |
| BP-DB-05b | C2 | coluna gerada | `crn_unique` recalculada e idêntica | Sim | BLOCKED |
| BP-DB-05c | C1 | triggers | tupla normalizada completa (§3.3) de cada trigger restaurado = origem (corpo, `sql_mode`, `character_set_client`, `collation_connection`, `Database Collation`) | Sim | BLOCKED |
| BP-DB-05d | C4 | comportamento | `UPDATE`/`DELETE` em `history` → `45000` com a mensagem original; `INSERT` aceito | Sim | BLOCKED |
| BP-DB-05e | C3 | FKs | definições (`REFERENTIAL_CONSTRAINTS` + `KEY_COLUMN_USAGE`) = inventário; anti-join por FK = 0; INSERT órfão recusado | Sim | BLOCKED |
| BP-DB-05f | C2 | sessão | após restore, `@@FOREIGN_KEY_CHECKS` = 1 | Sim | BLOCKED |
| BP-DB-06 | C1 | trigger composto (forma B25 `BEGIN … IF … SIGNAL … END`) | `DELIMITER` correto; hash do corpo com `;` internos confere; restaurado igual | Sim | BLOCKED |
| BP-DB-07 | C1 | trigger criado numa collation e depois `ALTER DATABASE` para outra | envelope `ALTER DATABASE` presente; `Database Collation` preservada no restore | Sim | BLOCKED |
| BP-DB-08 | C1 | trigger criado por root com `DEFINER` de usuário inexistente no destino | restore como usuário comum funciona; DEFINER removido; resto do texto byte a byte igual | Sim | BLOCKED |
| BP-DB-09 | C7 | mesmo banco, usuário sem `TRIGGER` | backup falha com a mensagem de §3.5; sem `.partial` e sem arquivo final | Sim | BLOCKED |
| BP-DB-10a | §3.4 | transação já aberta na conexão | backup falha **sem** commit da transação de quem chamou | Sim | BLOCKED |
| BP-DB-10b | §3.4 | estresse: processo grava em 2 tabelas (início e fim da ordem alfabética) na mesma transação durante o dump de uma tabela grande | contagens iguais no dump; registrado como **evidência estatística**, não prova | Sim | BLOCKED |
| BP-DB-11 | C5 | uma tabela MyISAM / Aria / MEMORY (um cenário cada) | falha **antes** de criar arquivo (nem `.partial` nem final em `storage/backups/`); mensagem com tabela e motor; motor inalterado; no fluxo de update: para antes de mudar arquivos, manutenção restaurada | Sim | BLOCKED |
| BP-DB-12a | C6 | `aaa_big` + `ALTER TABLE zzz_late ADD COLUMN` após surgir o `.partial` | backup falha (checagem estrutural ou 1412, registrar qual); sem arquivos; `@@in_transaction=0`; DDL comprovadamente antes do fim do dump, senão **INCONCLUSIVE** | Sim | BLOCKED |
| BP-DB-12b | C6 | `CREATE TABLE` nova | idem 12a | Sim | BLOCKED |
| BP-DB-12c | C6 | `DROP TRIGGER` + `CREATE TRIGGER` mesmo nome, corpo diferente | idem 12a | Sim | BLOCKED |
| BP-DB-12d | C6 | `ALTER TABLE zzz_late ENGINE=MyISAM` | idem 12a | Sim | BLOCKED |
| BP-DB-12e | C6 | `ALTER TABLE aaa_big ADD COLUMN` (tabela já lida) | `ALTER` espera o `COMMIT`; backup **sucede**; dump consistente com a estrutura antiga; `ALTER` termina depois | Sim | BLOCKED |
| BP-DB-13 | §3.1.7 | tabela removida entre a listagem e a leitura | falha com `ROLLBACK`; sem `.partial`; `@@in_transaction=0` | Sim | BLOCKED |
| BP-LIVE-01 | C1, §4.2.5 | no fluxo de update, logo após o dump | conjunto de triggers relido do banco vivo **idêntico** ao inventário (tupla inteira); diferença → update para antes de mudar arquivos | Sim | BLOCKED |

### 4.4 Antes/depois (§5.3) e ambientes/regressão (§5.4)

| ID | Critério | Setup | Esperado | MariaDB? | Estado |
|---|---|---|---|---|---|
| BP-H-01 | C8 | BP-DB-01…05 com o `migration_backup()` **atual** do consolidado | H1: restore para em FK → "reproduzida"; senão "descartada"; relatório diz qual | Sim | BLOCKED |
| BP-H-02 | C8 | idem, registrando o `sql_mode` | H2 (`crn_unique` recebe valor explícito: aviso ou erro 1906) → reproduzida/descartada | Sim | BLOCKED |
| BP-H-03 | C8 (R2) | idem | ausência dos triggers no restore **reproduzida** | Sim | BLOCKED |
| BP-ENV-01 | C2 | MariaDB 10.11 + PHP 8.3.37, WSL FNB-GAMINGPC, `/usr/bin/php8.3` | todos os BP-DB PASS | Sim | BLOCKED |
| BP-ENV-02 | C2 | MariaDB 11.8.6 + PHP 8.3.37, idem; nunca `fnhost` | todos os BP-DB PASS | Sim | BLOCKED |
| BP-REG-01 | C9 | `composer test`, PHPStan nível 4, Pest | `RESULT: ALL OK`; PHPStan e Pest com resultado próprio (passou/falhou/não rodou) | Não (suíte) / Sim (cenário real) | BLOCKED |

Nota de merge (rev3 §3.5): o cenário MariaDB atual usa schema sintético **sem** `history`; com a regra de triggers obrigatórios, ele precisa ganhar `history` e os dois triggers, senão os cenários existentes (`real_success` etc.) passam a falhar. Isso afeta L3-UE-01 no dia em que o B+ for implementado.

## 5. Lacunas e riscos de cobertura

| # | Lacuna / risco | Impacto | Recomendação |
|---|---|---|---|
| G1 | **O runner conta SKIP como "ok"** (rc=0 sem linha `FAIL`). `v170_update_engine_mariadb_test` sem servidor, `ovn_dispatch_reliability_test`/`v130pl1_scan_js_runtime_test`/`v140pl4_references_test` sem Node, cenários `runuser`/`posix_mkfifo` — todos entram em "131/131 ok" | `ALL OK` pode esconder partes não executadas | todo relatório lista os `^SKIP` por teste (§2 L1); não alterar o runner sem aprovação |
| G2 | `v130pl2_dock_improvements_test` **pula a checagem JS em silêncio** quando falta `node` (sem linha SKIP) | falso PASS em ambiente sem Node | garantir `node` no `PATH`; anotar como risco |
| G3 | O runner **repete uma vez** um teste que falhou e não informa | instabilidade escondida | rodar cada teste isoladamente 2× em QA |
| G4 | **Trigger composto B25 nunca executado num servidor real**; 023 não aprovada/ausente | aceitação do executor só por splitter/fuzz | L3-B25-01…11 com fixture |
| G5 | **Paridade `TRIM`/`REGEXP_REPLACE` (SQL) × `trim`/`preg_replace` (PHP)** não verificada; `\s` × `[[:space:]]`, `TRIM` só remove espaço, possível case-insensitivity com collation `_ci` | limpeza de IP recusada pelo trigger e só logada | L3-B25-07 |
| G6 | `history_ip_cleanup` só é testado em **SQLite** (`v127pl22_security_integration_test`), onde não há trigger; **nenhum teste** verifica o novo `error_log` (B25 overnight) | regressão do log passaria despercebida | L3-B25-08 / M-OVN-28; teste unitário com PDO que lança exceção (futuro, com autorização) |
| G7 | MariaDB 11.8: evidência 22/22 é do código da **rodada 2**; a consolidada (novo `sql_statements.php`, copiado pelo fixture) só rodou em **10.11.14** (execução do QA) | compatibilidade 11.8 da árvore final não provada | L3-UE-01 |
| G8 | Divergência SKIP (coordenador) × PASS em 10.11.14 (QA) para `v170_update_engine_mariadb_test` | relatos conflitantes | registrar ambiente/usuário de cada execução |
| G9 | **PHPStan nível 4 e Pest NOT RUN** na consolidada; o parser novo (`sql_statements.php`, 820 linhas) nunca passou pelo analisador | erros de tipo só no WSL | L2; esperar só os 2 achados conhecidos |
| G10 | **Nenhuma conferência em navegador** (overnight: nenhuma; UE: só harness) | CLAUDE.md §6 não cumprido | §3, 42 linhas, D+M |
| G11 | `v161_migration_sql_splitter_test.php:156` fixa "23 migration files" (e `schema.sql = 23` na :169) | quebra na chegada da 023/024 | ajustar junto com a integração aprovada |
| G12 | Dump do banco **sem triggers** (R2); restaurar recria `history` sem append-only; `update_verify_db_backup()` não detecta | restauração perde a proteção de auditoria | Backup B+ (§4), BLOCKED |
| G13 | Instalações sem `run-state.json` não têm a guarda nova de manutenção | proteção não retroativa | documentar no plano de implantação |
| G14 | Lacunas dedicadas do UE: falha isolada da gravação da fase `backup`; falha ao remover `run-state.json` em `update_finalize()`; `recover_phase_rollback` usa estado ajustado pelo teste | só análise de código | manter documentado |
| G15 | Comandos administrativos ainda aceitos pelo executor: `UNINSTALL`, `RESET`, `PURGE`, `CHANGE MASTER`, `CREATE/DROP/ALTER/RENAME USER`, `SET PASSWORD`, `SET ROLE` | hardening parcial | decisão futura |
| G16 | B23 (desfazer carregamento): sem teste de concorrência (dois admins / desfazer durante leitura); B20 (correções simultâneas) segue pendente | estado inconsistente raro | M-OVN-26/27 + decisão |
| G17 | B21 (texto longo invade quadro 16 do CMR) pendente, sem regressão visual de PDF; B22 muda conteúdo do quadro 4 sem comparação de PDF | layout do CMR só manual | M-OVN-06/22/23 com impressão real |
| G18 | Suíte altera `storage/migrations/last-error.json` (confirmado na cópia do QA) | manifestos/ZIP sujos se não restaurado | restaurar antes de empacotar |
| G19 | Testes dependentes do relógio (90 dias, Amsterdã, janela de reimpressão) e de root (`runuser`, MariaDB) | resultados variam por ambiente | registrar data/TZ/usuário em cada evidência |
| G20 | Sem limite de tentativas de senha nas ações do UE; validação lê entradas do ZIP inteiras em memória | risco operacional conhecido | fora do escopo de QA; documentado no UE |
| G21 | Existe `ESPECIFICACAO_backup_B+_rev3.1.md`; o plano §4 segue a rev3 por instrução | possível desalinhamento | conferir `rev3_to_rev3.1.diff` antes de implementar testes |

## 6. Arquivos deste trabalho

- `scratchpad/agents/qa/QA_SUITE.md` — este documento
- `scratchpad/agents/qa/runs/per_test.txt` — rc, tempo e contadores por teste (execução do QA)
- `scratchpad/agents/qa/runs/out/*.out` — saída completa de cada um dos 131 testes
- `scratchpad/agents/qa/runs/inventory_rows.md` — linhas do inventário geradas por script
- `scratchpad/agents/qa/runs/cons_before.sha256` — manifesto da árvore consolidada (idêntico antes e depois)
- `scratchpad/agents/qa/tmp/sim79` — cópia descartável usada nas execuções

# fnControl — registro de decisões de engenharia
Documento de contexto. **Não** é instrução operacional; para regras de
código, consultar `CLAUDE.md`.
> **Nota de transição (2026-11-22):** o `CLAUDE.md` atual é o FNCTRL Development Framework 3.0. Referências a "CLAUDE.md" neste documento, incluindo as seções numeradas (§4, §5, §7, §10, §12) citadas em notas técnicas e no histórico de decisões, são históricas e apontam para a Revisão 2.1 do CLAUDE.md anterior, removida nessa transição (último commit: `b8b7bdb`). Não são instruções operacionais atuais. As decisões aprovadas abaixo permanecem válidas, e as recomendações pendentes permanecem pendentes.
> A aprovação deste documento não descongela o atualizador, não autoriza
> alterações no banco e não inicia nenhuma implementação. É a aprovação
> das regras de engenharia e governança do FNCTRL.
## Governança
- **Claude Code** — desenvolve, investiga, apresenta evidências.
- **ChatGPT** — revisão técnica independente. Não implementa.
- **Felipe** — proprietário. Decide, aprova, autoriza.
## Fatos confirmados por inspeção (leitura estática)
> Os fatos técnicos deste documento refletem o código e o ambiente
> disponíveis na inspeção registrada. Não devem ser interpretados
> automaticamente como confirmação do estado atual de produção. Uma nova
> verificação é necessária quando a decisão depender desse estado —
> especialmente para versões, migrações, configurações e arquivos que
> podem ter mudado desde a inspeção.
- Sem autoload. `bootstrap.php` carrega 14 arquivos; `product.php` e
  `license*.php` entram por `require_once` de outros arquivos;
  `install.php` só pelo instalador; `migration_journal.php` só por teste.
- `public/install/` não existe; instalador é CLI em
  `bin/fncontrol-install.php`.
- `system_updates.php` (underscore, não hyphen).
- `phpstan.neon`: level 4, paths `app/core|views|data`, `public`, `bin`;
  `tests/` fora. Sem baseline, sem `ignoreErrors`. `phpVersion: 80300`.
- PHPStan não instalado no ambiente de inspeção; runner imprime "skipped".
- `tests/v130pl8_phpstan_level_test.php` exige `level >= 4`.
- CSRF em todos os POST identificados; login e logout também.
- Não há webhooks nem endpoints de entrada autenticados por assinatura.
- Migração: sem transação por arquivo; registro após conclusão integral;
  reexecução integral após falha parcial; checksum gravado e **nunca
  comparado**.
- `update_safe_path` bloqueia `storage`, `install.lock`, `config.php`;
  **não** bloqueia `public/install/`.
- `VERSION` só escrito por `update_write_version()`.
- `requires == VERSION` (igual). `version > VERSION`. Downgrade bloqueado.
- `app/data/changelog.php` editado à mão; última entrada 1.3.0 com
  VERSION 1.6.0.
- `VERSION.chk` contém 1.0.14; nenhum código o lê (segundo
  `PATCH_v1.2.7-pl19.md:27`).
- Dois `009`: `009_cmr_carton_unit.sql`, `009_label_templates.sql`.
- Dois CSVs: `data/cmr_field_positions_mm.csv` (SHA `abd80df7…`) e
  `app/data/cmr_field_positions_mm.csv` (SHA `3cb0f704…`).
- `docs/SPEC.md` diverge: `app/Core/` vs `app/core/`. Escape: o SPEC
  indica `e(string): string`; o código define `h(mixed): string` em
  `app/core/helpers.php:6`, única implementação direta de escape HTML
  identificada nos diretórios analisados (`app/core/`, `app/views/` e
  `public/`), e `e(string): string` em `app/core/helpers.php:360`,
  wrapper que só chama `h()`, sem chamadas em `app/` e `public/`.
  Diferença de convenção, não de função ausente.
- Diretório **não é repositório Git** no ambiente de inspeção.
## Decisões pendentes (14)
Status: **recomendação técnica**, aguardando aprovação de Felipe.
Aprovar qualquer uma delas não descongela o atualizador nem autoriza
alterações no banco.
| # | Item | Estado atual | Recomendação |
|---|---|---|---|
| 1 | PHPStan nível 6 | Level 4 global; sem mecanismo por código novo | Manter nível 4 global temporariamente; definir estratégia específica depois |
| 2 | Onde executar PHPStan | Não instalado; runner pula | Desenvolvimento e CI; não requisito em produção |
| 3 | Migração manual | Código não distingue ambiente | Em produção, migração exige **implantação formalmente aprovada**, com escopo, backup, plano de execução e validação. Não basta existir página administrativa que execute migrações. Em desenvolvimento, execução manual pode ser autorizada. A infraestrutura do atualizador **permanece congelada**. |
| 4 | SemVer + `plN` | `requires == VERSION`; `plN` manual | SemVer como **política futura** de versionamento oficial; `plN` como identificador histórico/interno. **Não presumir** que o atualizador atual já implementa a especificação SemVer completa. |
| 5 | `customers.review`/`merge` | Fora do catálogo; só admin passa | Investigar intenção funcional antes de adicionar |
| 6 | `image.php` pública | Serve uploads sem login | Pendência de segurança e finalidade funcional |
| 7 | Ordem CSRF/permissão | Varia por arquivo | Avaliar padronização com CSRF primeiro |
| 8 | PHPStan em `tests/` | Fora | Não incluir agora; reavaliar depois |
| 9 | PHP 8.3 ou 8.5 | Composer >=8.3; PHPStan 8.3 | Manter mínimo 8.3 até decisão de elevar |
| 10 | Changelog | Parado em 1.3.0 | `app/data/changelog.php` como fonte oficial, com sincronização em releases |
| 11 | Idioma dos documentos | Mistura PT/EN | Código em inglês; docs técnicos preferencialmente em inglês; instruções pessoais podem ser em PT |
| 12 | `docs/SPEC.md` | Diverge do código | Referência funcional, subordinada ao `CLAUDE.md` |
| 13 | Arquivos legados na raiz | `VERSION.chk`, `CHECKSUMS.sha256`, `CHANGELOG.md` | Não excluir nem reorganizar sem auditoria e aprovação |
| 14 | CSV duplicado e dois `009` | Ambos existem | Manter pendente; não corrigir durante outra tarefa |
## Notas técnicas que não são decisões
- **Checksum de migração gravado, nunca comparado** (`migrations.php:39-45`).
  Numa auditoria anterior, produção mostrava diferença em `016`.
  Corrigir toca o executor — só com aprovação específica.
- **`public/install/` não bloqueado por `update_safe_path`.** A regra
  de empacotamento é política; se virar garantia técnica, é linha na
  lista de segmentos proibidos — também toca o atualizador.
- **Ordem `csrf_check`/`require_perm`** varia por arquivo. Padronizar é
  decisão 7; mudar não altera a proteção, só o código de erro em
  requisição sem token (419 vs 403).
## Áreas congeladas
- Atualizador (`system_updates.php`, página Atualizações, JS,
  validação de `manifest.json`, sha256, instalação de patch, rollback):
  **infraestrutura congelada.** Leitura permitida; alteração só com
  aprovação explícita de Felipe em tarefa específica.
## Current Project Status
State as of 2026-11-21. These are not approvals; they record what is
**not** authorized.
| Item | Status |
|---|---|
| DM-3 | Not authorized |
| DM-4 | Not authorized |
| Packaging / release / deployment | Not authorized |
| Update Engine (updater) | Frozen (see "Áreas congeladas") |
| Production | Out of scope; no access and no change authorized |
None of the 14 pending decisions above has been formally approved.
They remain technical recommendations.
## Approved Decision History
Chronological order. Each entry records the date, the decision and who
approved it. A favourable review by ChatGPT is a condition, not an
authorization.
### 2026-11-21 — Governance v2.0
- `CLAUDE.md` v2.0 and this document applied to the repository.
- Approved by: Felipe.
### 2026-11-21 — DM-1 (colour tokens) — APPROVED
- `public/assets/app.css`: 155 tokens + 17 base variables (172 colour
  variables); expansion byte-identical to the frozen reference.
- Approved `app.css` SHA-256:
  `96fcea93fd9da756d9961b6bee87b94c405a12dc61b4923cb11b8eca1472ca12`.
- Approved by: Felipe.
### 2026-11-21 — DM-2 (dark palette) — design decisions
- Decisions 1–5 approved.
- Decision 6 (PDF regression) deferred to DM-4 as an acceptance item.
  It is not reported as done in DM-2.
- Option A approved for the placeholder colour when printing in the dark
  theme.
- Approved by: Felipe.
### 2026-11-21 — DM-2 — implementation authorized
- Against Technical Plan Revision 6, SHA-256
  `a882489b782838c4ef402b7624854badae71d2d6783af3fa5d53062d24e2aacf`.
- Adjustments approved during implementation:
  1. removal of the END marker from the DM-2 block (compatibility with
     test `v127pl2`, which requires the file to end with `}`);
  2. narrow-screen print rule `@media print and (max-width:760px)` for
     the global search placeholder, protected by 760/761 px boundary
     tests.
- Approved by: Felipe.
### 2026-11-21 — DM-2 — CLOSED AND APPROVED
- After a favourable independent technical review.
- Final `app.css` SHA-256:
  `79df6222a92da415d747d3ae7dfcda8500c112318bcc22177c9cdf8a73ea26d4`.
- Delivery: `dm2_impl_r2.zip`; 8 files as listed in the diff.
- Recorded caveats: PHPStan and Pest were not run; do not consider them
  passed.
- This approval closes DM-2 only.
- Approved by: Felipe.

### 2026-11-22 — CRN/PO D8 (uniqueness scope) — APPROVED
- Decision: one FNCTRL installation represents one warehouse (plan D8 in
  `FNCTRL_PLANO_TECNICO_REFERENCIAS.md`; history in `FNCTRL_DECISION_LOG.md`, DL-017).
- PO is unique within each installation. The same PO may exist in different
  installations.
- CRN remains globally unique within each installation.
- No `warehouses` entity and no `warehouse_id` column.
- The table-level unique key `uq_po_key` on `shipment_refs.po_key` already
  gives per-installation uniqueness; migration 023 is not changed for this.
- This decision does not approve stage 1 and does not validate migration 023;
  both depend on validation on MariaDB 11.8.
- Approved by: Felipe.

### 2026-11-22 — CRN/PO Stage 1 — VALIDATED ON MARIADB 11.8.6 AND FORMALLY CLOSED
- Decision: DL-018 in `FNCTRL_DECISION_LOG.md`.
- Environment: MariaDB 11.8.6-MariaDB-5ubuntu0.1 (Ubuntu), local WSL server, disposable
  database per scenario, test user `crnpo_test` (no production connection).
- Result: 68/68 checks PASS over 21 scenarios (S0..S20). No FAIL and no MISMATCH in
  execution `evidence-2026112221154030444` (run `2026112221154030444`).
- Mandatory points: S1, S2, S16 and S20 PASS. Direct write to the generated `po_key`
  fails with errno 1906 (checked by token `po_key`). Driver: 10 files of 001..009
  marked and 14 migrations applied (010..023).
- Product code: no change after `3298f1f`. The only commit after it is the docs-only
  `caf20d8`. Migration 023 is unchanged.
- Validation tooling corrections (not product code): preflight markers in comments
  (MariaDB strips them from `PROCESSLIST.INFO`); grants `TRIGGER`, `CREATE ROUTINE`,
  `ALTER ROUTINE`; `try_exec` handler also covers SQLWARNING (error 1265, class 01);
  case-sensitive check for the duplicate PO rows in S18 (BINARY); errno of S5 fixed at
  1906. Details: `RELATORIO_CORRECOES.md` of the validation kit, Rodada 4.
- Accepted observations: `PROCESS` global on the test user (test server only);
  SQLWARNING handling is conservative (a warning in an `ok` statement is recorded as FAIL).
- Not done: Stage 2 not started. No push, merge, tag, release or deploy.
- Approved by: Felipe.

### 2026-11-22 — CRN/PO stage 2 — business rules approved (DL-019)
- Approved by Felipe: CMR prints the PO of any line that has one; Shop Orders
  stays undefined (gap, not implemented); PO normalization unchanged; cancelled
  shipments keep references reserved; justification minimum 10 characters; the
  `admin` role is the authority. Details: `FNCTRL_DECISION_LOG.md`, DL-019.
- Status of stage 2: implemented and tested locally (SQLite and PHP suite).
  MariaDB 11.8 validation is pending on Felipe's WSL server. Stage 2 is not
  closed until that validation passes.

### 2026-11-22 — CRN/PO stage 2 — final decisions (DL-020) and review fixes
- Approved by Felipe: PO on CMR up to 10 pt; PO on pallet labels for non-Amazon
  CRN + PO lines; Shop Orders investigated and not defined in the repository
  (no workflow); changelog "Unreleased" section; direct HTTP test approved.
  Details: `FNCTRL_DECISION_LOG.md`, DL-020.
- Review fix (not a product decision): `RELEASE_LOCK('cmr_shipment_write')` now
  runs after `COMMIT` in `save_shipment`, `mark_loaded`, `revert_loaded` and
  `cancel_shipment`. Before, the lock could be released while the transaction
  was still open. Guarded by a static check in `tests/crn_po_stage2_test.php`.
- Open after this review (decisions for Felipe, not implemented):
  - Reverting a loading lets a correction through again (scenario S5 in
    `FNCTRL_PLANO_TECNICO_REFERENCIAS.md`). The current test S11 records this
    behaviour; it is not an approved rule.
  - The stage 2 rule "cancelled shipment keeps references reserved" (DL-019 item
    4) supersedes the cancel-archives rule (R11) in the technical plan.
  - Long CRN values in label boxes still shrink to a small font (same as PO).
  - Direct HTTP POST test: needs a configured test installation (login, 2FA,
    licence and test users). It was not executed.

### 2026-11-22 — CRN/PO stage 2 — open items closed (DL-021)
- Approved by Felipe: a shipment loaded once is never corrected again (I1,
  `first_loaded_at`, migration 025); cancellation keeps references reserved; labels
  keep CRN and PO on one line until physical validation; CMR PO minimum 7 pt.
  Details: `FNCTRL_DECISION_LOG.md`, DL-021.
- Implemented: migration 025; first loading kept in `mark_loaded`; correction blocked
  in `save_shipment`, in the correction form and in the list action; `MiniPDF::text`
  takes a per-call minimum size.
- Pending: MariaDB run of the new commit (S11 changed); HTTP test; physical check of
  labels (decision c).

### 2026-11-23 — CRN/PO stage 2: technical closure and environment pendency (DL-022)
- Closed technically on `d2c4d9a`. Evidence and scope: DL-022.
- HTTP test (`tests/crn_po_stage2_http_test.php`): 18 passed, 0 failed, on the WSL test
  server, with a fresh test installation, real logins with cookie jars per role, a
  shipment with a CRN reference, and database snapshots before and after each request.
- MariaDB 11.8.6 test (`tests/crn_po_stage2_mariadb_test.php`): ALL OK, S1 to S14, on
  WSL, with the test users of `fnctrl_test_*`. Its temporary databases were dropped.
- Full suite on WSL: lint 215/215; tests 130/131. Pending: one test, see below.

#### Environment pendency: `v161_update_apply_regression_test.php`
- Observed: on WSL (Ubuntu, PHP 8.6.0 from the Sury repository, MariaDB 11.8.6), the
  test reports `update_apply regression: 29 scenarios, 0 skipped, 3 failed checks`.
  The three failing checks are:
  - `[opcache_false] child really ran without OPcache (replaced function used)`
  - `[opcache_throws] WARNING for opcache_reset() throwing ...`
  - `[opcache_true] control: no OPcache warning when the reset succeeds`
- Why it is about OPcache: the three checks are the only ones that depend on the
  state of OPcache in the CLI. The test itself documents that it runs its children with
  `php -n -d extension=zip`, so that OPcache is not loaded, and that normal runs expect
  `opcache.enable_cli=0`. On this WSL, the child still reports the OPcache function
  as active, and the control run prints the "reset returned false" warning. The test's
  assumption about OPcache does not hold on this PHP build. This is a diagnosis from the
  test output, not a root cause confirmed by inspecting the PHP build.
- Not a regression of stage 2: on `8246bee` (the base of `feat/crn-po-model-stage2`,
  which is `main`), the same test gives the same three failed checks. No commit of the
  branch changes `app/core/system_updates.php`, the test or the update flow.
- Tests that passed in the same run: the other 130 tests of the suite, including the
  stage 2 static, CMR, labels and changelog tests, and the whole MariaDB and HTTP runs
  above. The 29 update scenarios were run, none skipped; the three failed checks are the
  only failures.
- Not weakened: the test was not changed, and its checks were not reclassified as passes.
- Reproduce (read only, on WSL):
  ```
  php -n -m | grep -i opcache
  php -n -r 'var_dump(function_exists("opcache_reset"), ini_get("opcache.enable_cli"));'
  php -m | grep -i opcache
  php -i | grep -i "opcache.enable_cli"
  php tests/v161_update_apply_regression_test.php | tail -3
  ```
  If `php -n -m` still lists opcache, OPcache is built into this PHP binary and cannot be
  unloaded with `-n`. That would confirm the cause above.
- Resolution options, no change to the test: run this test on a PHP build where OPcache is
  not built in, or accept it as an environment pendency in the test environment until
  that build is available. Any change to the test's expectations needs a separate decision.
- Owner: Felipe decides whether the pendency is accepted for closing stage 2 (DL-022, item 3).

### 2026-11-23 — Installer hardening: extensions, loopback HTTP, partial installs, MariaDB check

Scope: `bin/fncontrol-install.php`, `app/core/install.php`, `lang/{en,pt,nl}.php`, `tests/installer_*`. No
business rule and no product behaviour changed. Commits: `24a0c32` (extensions and loopback HTTP) and the follow-up
commit that adds the partial-install and MariaDB checks.

- **Extensions (24a0c32).** `FN_INSTALL_EXTENSIONS` now includes `zip`, `curl`, `iconv` and `fileinfo`, because the
  application uses them at run time (system updates and backups, licence activation and customer verification, PDF
  text, upload validation by real content). Before, a missing one passed the preflight and failed later.
- **Site address (24a0c32).** `base_url` accepts plain `http://` only for `127.0.0.1` and `localhost`, for
  development and tests. Any other host must use `https://`.
- **Refuses a configured site first.** The CLI checks for `config.php` before any database work and fails with
  `install_err_config_exists`. The header of the script already promised this; the code only refused indirectly.
- **MariaDB server check.** `install_mariadb_error()` runs after connecting and reads `SELECT VERSION()`. It accepts
  MariaDB 10.6 and newer. 10.6 is the oldest LTS line that the schema supports (ADD COLUMN IF NOT EXISTS, generated
  columns, ADD UNIQUE KEY IF NOT EXISTS). 11.8 is the tested target. MySQL and other vendors are refused, because the
  project has not been run against them. Changing the minimum or accepting MySQL is a support decision, not a code
  fix.
- **Partial install.** `install_is_partial()` detects tables without `config.php`: an earlier run stopped before the
  last step, or the database belongs to another system. The CLI refuses with `install_err_db_partial`, which reports
  the database name and the table count and says the installer never drops data. Recovery is manual: empty the
  database, then run the installer again. The installer does not drop tables automatically, on purpose.
- **Failure during install.** `install_run()` executes DDL, which MariaDB auto-commits, so the run is not atomic. A
  failure in the middle leaves tables and no `config.php`. The CLI then prints `install_err_cleanup`. The partial-install
  check above makes the next run refuse with a clear message. A transactional or resumable installer would need a new
  design and is not planned.
- **Licence and installation are decoupled.** The installer writes no licence file, key or setting, and calls no
  `license_*` function. The 3-day trial starts at the first licence check after installation (`license_trial_started`
  is written then, by `license_state()`). A licence is bound to the host of `base_url`, so changing the domain after
  installation invalidates it. A test guards the decoupling so that any change to it is a decision.
- **Tests.** `tests/installer_recovery_test.php`: pure checks (MariaDB version rules, partial detection, message
  placeholders in en/pt/nl, CLI order of checks, licence decoupling). The integration part (clean install, repeated
  install, partial install, temporary database dropped) runs only with `FN_TEST_MARIADB_DSN` on a disposable MariaDB
  test server. It refuses root, as the installer does, and it runs in a temporary copy of the repository, so no
  `config.php` is written into the working tree. **Status: NOT EXECUTED in this session** (sandbox runs as root and has
  no MariaDB server).
- **Not done.** Web setup page (`app/views/setup.php`) does not call the installer functions; it is not covered by the
  new checks. Dump-based backup before a fresh install is not implemented (the installer creates an empty database
  only).

### 2026-11-23 — Quality review, priority 3 (static pass)

Method: static checks over `app/`, `public/` and `bin/`, plus the existing test suite. No behaviour change was made
in this pass; the findings below are recorded for decision.

Checked, no defect found:
- Translation keys used in code exist in `en`; `pt` and `nl` have the same key set as `en` and no empty values
  (1368 keys each). The 17 unresolved patterns are dynamic prefixes (`status_`, `perm_`, `license_*`), not missing keys.
- Every POST page calls `csrf_check()`. `auth.php` answers a JSON session-status request and changes no state.
- Every `<?=` in views is escaped or outputs a boolean or constant.
- SQL built by string concatenation uses only integers (`(int)` casts or `max`/`min`) or constants. Pagination and
  the bulk-verification batch are covered.
- Migrations: every `ADD COLUMN`, `CREATE TABLE`, `ADD UNIQUE KEY` and `INSERT` is guarded for re-execution; the one
  unguarded-looking statement (013) is dynamic SQL guarded by a condition.
- All 56 redirects take their target from application code, not from request data.

Observations for decision (not changed):
- `role_permission_default()` and `can()` (`auth.php:210-228`): on a database error the permission lookup falls back
  to `permission_default()` instead of denying. This is a fail-open default; changing it is an access-policy decision.
- `customer_verification.php:69`: `add_history()` failures are swallowed, so a verification can happen without an audit
  row. The history logic is the audit trail (CLAUDE.md §4) and needs a decision before any change.
- RV-04 (PO length and character set) and RV-14 (characters outside Windows-1252 print as `?`) are unchanged; see
  `FNCTRL_REFERENCIAS_STATUS_CONSOLIDADO.md` section 7.
- Empty `catch` blocks (24 in total): 4 release the write lock after a rollback, and the rest are optional reads,
  cleanup or housekeeping that is deliberately non-blocking. None of them hides a failed write of business data.

### 2026-11-23 — Migration 002 analysis, functional coverage and risk register (priorities 2–4)

Scope: analysis and tests only. No historical migration, no production data and no existing database was changed.
Environment for this pass: the sandbox has no MariaDB and no WSL test server reachable (see "Execution status").

**Migration 002 (`002_shipment_refs.sql`), answered by code reading**

1. *Re-executable?* Each statement is idempotent or fails safely: `ADD COLUMN IF NOT EXISTS`, `UPDATE ... WHERE
   ref_value IS NULL`, `MODIFY ref_value ... NOT NULL` (passes once the update has run), `ADD COLUMN IF NOT EXISTS
   crn_unique`, `DELETE ... WHERE active=0` (no-op after the first success, since nothing writes `active=0` today) and two
   `ADD UNIQUE KEY IF NOT EXISTS`. The runner records `schema_migrations` only after every statement succeeds
   (`migrations.php`), so a failed run is retried from 002. **Yes, with one condition: the unique keys must not collide.**
2. *Interrupted after the DELETE and before the index?* Each statement auto-commits (DDL and autocommit DML). The
   inactive rows are gone from the live database, and the columns and normalisation are in place. The next run completes
   the index without deleting anything else, so no further loss happens. The deleted rows can only be recovered from the
   pre-migration dump.
3. *Index already exists?* `IF NOT EXISTS` skips it without error. **Risk:** the check is by name, not by definition. A
   legacy index named `uq_crn_new` or `uq_sh_position` with other columns would be kept silently, and the migration would
   report success. This must be checked on a copy (`SHOW CREATE TABLE shipment_refs`) before running. It is an
   assumption about MariaDB's `IF NOT EXISTS` on indexes and is **not verified** on 11.8 here.
4. *Data loss?* Yes, for legacy inactive lines. `shipment_refs_archive` (migration 024) does not exist when 002 runs, so the
   deleted lines are not archived anywhere except the dump. The dump is taken by both production paths before any
   migration runs: the updater (`update_backup_database`, `system_updates.php:210`) and the manual "migrate" action
   (`update-database.php`, which needs confirmation). The dump is a PHP export of every base table; it is not verified
   afterwards (no row counts, no checksum) and no restore has been tested. A run started outside these two paths has no
   backup.
5. *Safe on MariaDB 11.8?* The constructs are the same as migration 023, which was validated on MariaDB 11.8.6 in stage
   1. Migration 002 itself has not been run on 11.8 against legacy-shaped data. DDL is not transactional in MariaDB, so the
   safety of 002 is "resumable", not "atomic".
6. *Safer without silently changing history?* Options, none applied:
   - **A. Preflight gate in the runner (no migration file change).** Before running 002, refuse if `shipment_refs` has
     `active=0` rows or duplicate normalised CRNs among active lines, and report the counts. This changes the executor used
     by the updater, so it needs your authorisation (CLAUDE.md §2).
   - **B. New migration after 024 that archives inactive rows.** Does not help: 002 runs first on legacy databases, and
     renumbering a historical migration is not allowed.
   - **C. Edit 002 to copy inactive rows into a new table before the DELETE** (`CREATE TABLE IF NOT EXISTS ... SELECT`, then
     `INSERT IGNORE`). This is the only option that stops the loss on its own. It changes an applied migration file, so it
     needs your explicit decision and a risk assessment (CLAUDE.md §4).
   - **D. Keep the inactive rows and make the unique keys cover only active lines.** Changes the schema meaning of
     `crn_unique`. Needs a product decision.

   **Read-only diagnostic for you to run on a copy of a legacy database (not production):**
   ```sql
   SELECT COUNT(*) AS inactive_rows FROM shipment_refs WHERE active = 0;
   SELECT UPPER(REGEXP_REPLACE(TRIM(COALESCE(crn_display, crn)), '[[:space:]\\-_./]', '')) AS k, COUNT(*) AS c
     FROM shipment_refs WHERE active = 1 GROUP BY k HAVING c > 1;   -- non-empty result = 002 will fail on uq_crn_new
   SELECT version FROM schema_migrations WHERE version LIKE '002%' OR version LIKE '023%' OR version LIKE '024%';
   ```

**Functional coverage (prioritised flows)**

- `tests/crn_po_stage2_mariadb_test.php` (needs MariaDB): create with CRN and PO (S1), PO-only (S2), reservation and
  uniqueness across shipments and installations (S3, S5, S10, S12, S14), corrections and revisions (S6–S9), loaded, revert
  and "loaded is never corrected" (S11), authorisation inside `save_shipment()` (S7, S8, S13). **New, S15:** cancelling keeps
  the CRN and PO reserved, archives nothing, writes one `Cancelled` history event, refuses reuse of the CRN, and history rows
  cannot be updated (append-only trigger).
- `tests/crn_po_stage2_cmr_test.php` (no database): the CMR prints the PO of every line, long POs are shortened in their box.
- Not covered by an automated test: printing the physical label after a database change, and the scanner flow. Both are
  outside this pass.

**Risk register (priority 4), current behaviour and recommendation. Items already in section 7 of the status document are
referenced, not repeated.**

- *Fail-open permission fallback (`auth.php:210-228`).* Behaviour: if the `role_permissions` or `user_permissions` read
  fails, `role_permission_default()` is consulted, then `permission_default()`, which can grant a permission to a role.
  Impact: only during a database error, and a request that cannot read the database usually fails anyway. Risk scenario: a
  transient read error during a session where the default would grant a permission the role no longer has. Recommendation:
  deny on read failure for every role except admin. **Not changed: access policy, needs your approval.**
- *Swallowed failure to log a failed verification (`customer_verification.php:69`).* Behaviour:
  `customer_verification_log_failure()` catches any error from `add_history()`. Impact: only the audit row of a failed
  external request is lost; successful verifications are recorded by a path that is not wrapped. Risk scenario: a
  recurring external outage that cannot be counted from the history. Recommendation: keep the request non-blocking, but
  count failed writes in a log file or in the settings. **Not changed: touches the audit trail (CLAUDE.md §4).**
- *RV-03, RV-04, D12, D13, D15.* Current behaviour and decision owners are in section 7 of
  `FNCTRL_REFERENCIAS_STATUS_CONSOLIDADO.md`. No change in this pass, as instructed.

**Execution status (honest)**

- `tests/installer_recovery_test.php`, part 2 (integration): **NOT EXECUTED.** The sandbox runs as root, which the installer
  refuses by design, and there is no MariaDB server. The scenario "recovery after the operator empties the database" (D)
  was added in this pass and is also not executed.
- `tests/crn_po_stage2_mariadb_test.php` including S15: **NOT EXECUTED** (same reason). It is syntax-checked only.
- Priority 1 step "run on the WSL test server": **blocked**. The computer connected to this session is a Windows gaming PC
  whose Linux VM has no PHP and no MariaDB, and the warehouse PC's WSL is not reachable from here.

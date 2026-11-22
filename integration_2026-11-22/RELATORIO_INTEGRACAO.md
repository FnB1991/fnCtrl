# FNCTRL — Relatório de integração (estado atual: consolidado rev4.1)

**Atualizado em:** 2026-11-22, 09:05 UTC
**Consolidado atual:** rev4.1, em `rev4_1_b25_round4_1/`. ZIP `fnctrl_working_copy_sim79_consolidated_rev4_1_2026-11-22.zip`, sha `3ce15dd6f46df8e2c92154ae98c9882836b8d502606d21b3a4dfa6756598d825`, 3.016 arquivos.

**rev4.1 = rev4 + uma mudança só de teste** (autorizada pelo Felipe às 08:48): casos explícitos de `ALTER PACKAGE` e `ALTER PACKAGE BODY` em `tests/v170_migration_admin_extended_test.php` (`6e649862…` → `7122bbb6…`, 303 PASS). **`app/core/sql_statements.php` continua `fda611b652ef2ab02a81a47f0954fc3f042f2a42579cb13c4aaef77b93d24f99`.** O WSL (PHP 8.3.37 + MariaDB 11.8.6) foi executado de novo sobre o ZIP do rev4.1, às 08:56 UTC; as saídas brutas estão em `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/` e o resumo em `rev4_1_b25_round4_1/RESUMO_EXECUCAO_WSL_rev4_1.md`. As saídas do rev4 ficam em `rev4_1_b25_round4_1/evidence/rev4_codigo_identico/`, só como trilha.

**Situação da revisão (Felipe, 08:55):** round4.1 aprovado como complemento de testes; correção funcional e testes do executor round4 aceitos nesta etapa. Falta a validação final do consolidado atualizado.

O consolidado é uma cópia de desenvolvimento, integrada e testada. **Não está aprovado.** Não há release nem deploy. Aprovar o executor B25 e aprovar a migração 023 são decisões separadas, as duas do Felipe.

## 1. Composição

| Componente | Origem (sha do ZIP) | Situação no rev4 |
|---|---|---|
| Base | rev5 (`c566a619…`) | — |
| Update Engine R1 + R2 | round2 (`2e348c8f…`) | Mantido, sem reabertura. `system_updates.php` `aa50976d…`, `migrations.php` `b8c6ee15…` |
| Trabalho noturno | `c3be9598…` | Integrado (30 arquivos), sem a migração 023 |
| Executor B25 | **round4.1** (`576db122…`) | Integrado. Round4 aceito e round4.1 aprovado como complemento de testes (Felipe, 08:55). Os 6 arquivos do executor são idênticos ao `manifest_after_round4_1.sha256` (`rev4_1_b25_round4_1/evidence/executor_hashes_vs_round4_1.txt`). `sql_statements.php` `fda611b6…` |

Único conflito de merge: `lang/{en,pt,nl}.php`, onde dois blocos foram acrescentados no fim. Resolvido por união exata das chaves, sem nenhuma duplicata nova. Os outros arquivos são idênticos ao lado que os alterou (`rev4_1_b25_round4_1/evidence/integrity_check_rev4_1.txt`). Em relação ao rev4, muda só `v170_migration_admin_extended_test.php` (`manifest_changes_vs_consolidated_rev4.txt`).

Limites conferidos por hash: `VERSION` = `1.6.0`; `bootstrap.php`, `config.sample.php` e `app.css` (DM-3) iguais à rev5; `storage/` e `sql/` sem diferenças; não existe migração 023. Produção (CloudPanel / cmr.fnsolutions.online) e fnhost não foram tocados.

## 2. Tabela de execução

| Tarefa | Responsável | Estado anterior | Estado atual | Arquivos alterados | Testes executados | Evidências | Bloqueios | Próxima ação |
|---|---|---|---|---|---|---|---|---|
| Baseline do workspace | Integração | NOT RUN | **PASS** | nenhum | sha dos ZIPs de entrada + re-hash vs manifests | `baseline/` | — | — |
| Merge noturno + UE R2 | Integração | Cópias separadas | **PASS** (dev). Revisão independente: "tecnicamente consistente" | 30 do noturno + 3 de idioma (3-way) | integridade de 3.016 arquivos | `rev4_1_b25_round4_1/evidence/integrity_check_rev4_1.txt` | — | Aprovação do Felipe |
| Executor B25 round4.1 | Thread do B25 (implementação); integração sem reescrever | round3 não aprovado (`ALTER PROCEDURE/FUNCTION`) | Integrado. Round4 aceito nesta etapa e round4.1 aprovado como complemento de testes (08:55). Falta a validação final do consolidado | 6 arquivos do executor, iguais ao round4.1 | 7 testes do executor **PASS** (sandbox); teste estendido **303 PASS, 0 FAIL**, com `ALTER PACKAGE` e `ALTER PACKAGE BODY` em 3 modos SQL, direto e via PREPARE; sondagem da integração: `ALTER PROCEDURE/FUNCTION/PACKAGE` **rejeitados**, direto, via `PREPARE`, `SET @q` + `PREPARE`, `EXECUTE IMMEDIATE`, comentário executável e minúsculas | `rev4_1_b25_round4_1/evidence/v170_migration_admin_extended_test.out`, `executor_hashes_vs_round4_1.txt`; `…/rev4_codigo_identico/*_test.out`, `integration_probe_alter_routine.out` | Validação final do consolidado | Felipe |
| Suíte completa (sandbox) | Integração | — | **PASS** (rev4.1): lint 219/219, testes 133/133, `ALL OK`. PHPStan e Pest não instalados = **SKIP** | — | PHP 8.3.6 + MariaDB 10.11.14 descartável | `rev4_1_b25_round4_1/evidence/full_suite_consolidated_rev4_1_mariadb10.11.out` | — | — |
| Suíte completa (WSL FNB-GAMINGPC, ZIP rev4.1 `3ce15dd6…`) | Integração (controle remoto) | — | lint 219/219 **PASS**; testes 133/133 **PASS**; PHPStan **FAIL** (3); Pest **SKIP** → `RESULT: FAILED — phpstan` | — | PHP 8.3.37 | `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/2_run_tests_full.out` | PHPStan (§4) | — |
| PHPStan nível 4 (php8.3 direto) | Integração | — | **FAIL**: 2 erros pré-existentes | — | PHPStan 2.3.7 | `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/1_phpstan_level4.out` | Decisão já tomada (§4) | Tarefas separadas |
| UE em MariaDB 11.8.6 | Integração | — | **PASS** 22/22 | — | `v170_update_engine_mariadb_test` | `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/3_ue_mariadb_full.out` | — | — |
| Executor em MariaDB 11.8.6 | Integração | — | **PASS** 51/51 | — | `tools/b25_executor_mariadb_check.php` | `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/4_b25_mariadb_full.out` | — | — |
| SQL dinâmico em MariaDB 11.8.6 | Thread do B25 (script) + integração (execução) | — | **PASS** (todas; 62 checagens) | — | `tools/b25_dynamic_sql_mariadb_check.php` | `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/5_dynamic_sql_mariadb_full.out` | O script não executa `ALTER PROCEDURE/FUNCTION` no servidor. O bloqueio é do splitter, coberto pelo teste estendido e pela sondagem | — |
| Pest | — | — | **SKIP** (não faz parte do projeto) | — | — | — | — | — |
| Segurança SQL | Agente + revisões independentes | — | §3 | — | — | §3 | — | — |
| Suíte de QA | Agente QA | — | Preparada; checklist manual/browser **NOT RUN** | nenhum | — | `QA_SUITE.md` | Browser/servidor real | Felipe decide |
| Backup B+: implementação | — | Spec rev3.1 tecnicamente preparada | **BLOCKED** | nenhum | — | `update_engine/backup_triggers/` | Autorização do Felipe | — |
| Backup B+: testes | Agente QA + thread do B+ | — | Só especificação; execução **BLOCKED** | nenhum | — | `QA_SUITE.md` §4; `update_engine/backup_triggers/DEPENDENCIAS_E_PREPARACAO_TESTES.md` | Implementação não autorizada | — |
| Migração 023 / Opção A | — | Proposta atual não aprovada | **BLOCKED**, não tocada (decisão separada do executor) | nenhum | — | ausência conferida por hash | Aprovação do executor + migração nova | — |
| DM-3/DM-4, VERSION, release, deploy | — | Não autorizados | **SKIP** (não tocados) | nenhum | — | integrity_check | — | — |

## 3. Segurança SQL
- **Noturno:** sem bloqueador. Prepared statements nativos, `csrf_check` + permissão em todo POST novo (o undo exige admin), `h()` na saída. O undo do carregamento só faz INSERT no `history`. Os arquivos do noturno não mudaram desde a revisão feita na rev1.
- **Executor round4.1:** fecha a lacuna da revisão anterior. `ALTER PROCEDURE`, `ALTER FUNCTION` e `ALTER PACKAGE` são rejeitados também via SQL dinâmico; `ALTER PACKAGE` e `ALTER PACKAGE BODY` agora fazem parte do teste permanente (contrato). O SQL dinâmico continua bloqueado como no round3, e a migração 013 continua funcionando (testes de SQL dinâmico em 10.11 e 11.8.6).
- **Limitações registradas, fora do escopo desta rodada (decisão do Felipe):** triggers de instrução única aceitam corpos como `CALL p()`, `DO SLEEP(10)` e `SET @x = 1`; views com `SQL SECURITY DEFINER` continuam aceitas.
- **Risco F5 (já existe na produção 1.6.0):** o trigger append-only atual rejeita `history_ip_cleanup()`. Isso foi comprovado em MariaDB 11.8.6 (linhas "TODAY" em `rev4_1_b25_round4_1/evidence/wsl_fnb_gamingpc/raw/4_b25_mariadb_full.out`, rev4.1). Só a migração da Opção A resolve. INFO: `helpers.php:315` cita uma "migration 023" que não existe.

## 4. PHPStan (decisão do Felipe, 08:24 UTC)
| Achado | Pré-existente? | Tratamento |
|---|---|---|
| `app/core/license_online.php:130` (nullCoalesce.variable) | Sim, arquivo igual à rev5 | Tarefa independente |
| `bin/fncontrol-verify-customers.php:7` (`$argv`; só aparece pelo runner) | Sim, arquivo igual à rev5 | Tarefa independente |
| `app/core/sql_statements.php:111` (notIdentical.alwaysFalse; era :90 na rev5) | Sim, mesmo padrão | Corrigir depois de fechar o B25 |

Sem baseline e sem `ignoreErrors`. Resultado: `FAILED — phpstan`, não registrar `ALL OK`. A diferença entre 2 e 3 erros vem provavelmente de `bin/run-tests.php:62`: ele chama `vendor/bin/phpstan` sem `PHP_BINARY`, e o PHPStan roda com o `php` do PATH (8.6 no WSL). É hipótese, não confirmada.

## 5. Lacunas conhecidas
- O runner conta SKIP como ok e repete uma vez, sem avisar, um teste que falhou (`run-tests.php:7`).
- Não testados: servidor real (CloudPanel/PHP-FPM), UI no navegador (desktop/celular), build oficial do mariadb.org (os testes usaram o pacote do Ubuntu).

## 6. Conteúdo do diretório
| Caminho | Conteúdo |
|---|---|
| `RELATORIO_INTEGRACAO.md`, `CONFLITOS_E_DEPENDENCIAS.md` | Estado atual (rev4.1) |
| `QA_SUITE.md` | Suíte de QA (inventário, checklist manual, especificações do Backup B+) |
| `baseline/` | Hashes dos ZIPs de entrada e manifests de rev5, executor round1 e noturno |
| `rev4_1_b25_round4_1/` | **Consolidado atual**: ZIP; `manifest_consolidated_rev4_1.sha256`; `manifest_changes_vs_consolidated_rev4.txt`; `diffs/` (vs rev4 só teste, rev1, rev5); `evidence/` (suíte rev4.1, teste estendido, hashes do executor, `wsl_fnb_gamingpc/raw/` do rev4.1; `rev4_codigo_identico/` com sandbox, sondagem e WSL do rev4, só trilha); `RESUMO_EXECUCAO_WSL_rev4_1.md`; `wsl_raw_outputs_rev4_1_2026-11-22.zip` (as 10 saídas brutas + hashes); `tools/` |
| `historico/` | rev1, rev2 (superado), rev3 e rev4, mais os relatórios dessas rodadas: só trilha |
| `SHA256SUMS.txt` | Hash de todos os arquivos do diretório |

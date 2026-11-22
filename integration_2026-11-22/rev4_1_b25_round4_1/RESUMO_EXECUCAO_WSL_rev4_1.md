# Execução WSL do consolidado rev4.1 (FNB-GAMINGPC, 2026-11-22 ~08:56 UTC)

**Entrada:** `fnctrl_working_copy_sim79_consolidated_rev4_1_2026-11-22.zip`, sha `3ce15dd6f46df8e2c92154ae98c9882836b8d502606d21b3a4dfa6756598d825` (conferido no PC antes de rodar).
**Ambiente:** WSL2 Ubuntu 26.04; PHP 8.3.37 (`/usr/bin/php8.3`); PHPStan 2.3.7 (nível 4); MariaDB 11.8.6-MariaDB-5ubuntu0.1, um `mariadbd` descartável por teste. Execução por controle remoto: fase 1 como usuário (composer + PHPStan), fase 2 com `wsl -u root` (suíte e testes MariaDB). Nenhuma senha foi usada.
**`app/core/sql_statements.php` na cópia executada:** `fda611b652ef2ab02a81a47f0954fc3f042f2a42579cb13c4aaef77b93d24f99`.

| # | Execução | Código de saída | Resultado | Saída bruta |
|---|---|---|---|---|
| 1 | PHPStan nível 4 com php8.3 | 1 | **FAIL**: 2 erros pré-existentes (`license_online.php:130`, `sql_statements.php:111`) | `evidence/wsl_fnb_gamingpc/raw/1_phpstan_level4.out` |
| 2 | `bin/run-tests.php` (suíte completa) | 1 | lint 219/219 **PASS**; testes 133/133 **PASS**; PHPStan **FAIL** (3: os 2 acima + `bin/fncontrol-verify-customers.php:7`); Pest **SKIP** → `RESULT: FAILED — phpstan` | `2_run_tests.out`, `2_run_tests_full.out` |
| 3 | `v170_update_engine_mariadb_test` | 0 | **PASS** 22/22 | `3_ue_mariadb.out`, `3_ue_mariadb_full.out` |
| 4 | `tools/b25_executor_mariadb_check.php` | 0 | **PASS** 51/51 (inclui o F5: limpeza de IP rejeitada pelo trigger atual) | `4_b25_mariadb.out`, `4_b25_mariadb_full.out` |
| 5 | `tools/b25_dynamic_sql_mariadb_check.php` | 0 | **PASS** (todas as 62 checagens) | `5_dynamic_sql_mariadb.out`, `5_dynamic_sql_mariadb_full.out` |

`work_path` registra o diretório descartável usado no WSL.

**Leitura:** os 3 achados do PHPStan são pré-existentes (rev5) e seguem a decisão do Felipe (§4 do relatório); por isso a suíte não registra `ALL OK`. Lint, testes, UE, executor e SQL dinâmico passam em PHP 8.3.37 + MariaDB 11.8.6 com o código rev4.1. Isso é validação técnica, não aprovação.

## Conferência das saídas brutas (09:13 UTC)
Os 10 arquivos foram copiados direto de `C:\Users\fnbar\OneDrive\Documentos\Test\fnctrl_integration\rev4_1\out\` (sem reescrita) e conferidos byte a byte com `cmp`. Os hashes estão em `evidence/wsl_fnb_gamingpc/SHA256_raw.txt`. Conferência feita contra a tabela acima:
- `1_phpstan_level4.out`: cabeçalho com `zip: 3ce15dd6…`, PHP 8.3.37, PHPStan 2.3.7, nível 4; `Found 2 errors`; `PHPSTAN_EXIT=1`.
- `2_run_tests_full.out`: `lint: 219/219 ok`, `tests: 133/133 ok`, `Found 3 errors`, `pest: not installed (skipped)`, `RESULT: FAILED — phpstan`, `SUITE_EXIT=1`.
- `3_ue_mariadb_full.out`: MariaDB 11.8.6-MariaDB-5ubuntu0.1; `22 checks, 0 skipped, 0 failed`; `UE_MARIADB_EXIT=0`.
- `4_b25_mariadb(_full).out`: PHP 8.3.37 + MariaDB 11.8.6; `sql_statements.php sha256 fda611b6…4f99`; 51 linhas PASS, 0 FAIL; F5 nas 3 linhas "TODAY" (uma por modo SQL); `B25_CHECK_EXIT=0`.
- `5_dynamic_sql_mariadb(_full).out`: mesmo hash de `sql_statements.php`; 62 linhas PASS, 0 FAIL; `all checks passed`; `DYN_CHECK_EXIT=0`.

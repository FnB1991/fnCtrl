# Execução no WSL do FNB-GAMINGPC: consolidado rev4, 2026-11-22 ~08:37–08:45 UTC

Saídas brutas: `raw/`, copiadas do PC (`Documentos\Test\fnctrl_integration\rev4\out\`) sem alteração.
Ambiente: FNB-GAMINGPC, WSL `Ubuntu` v2; PHP 8.3.37; PHPStan 2.3.7; MariaDB descartável 11.8.6-MariaDB-5ubuntu0.1. Execução por controle remoto: fase 1 como usuário `felipe`, fase 2 com `wsl -u root`. Nenhum arquivo foi editado; fnhost e produção não foram tocados.
ZIP conferido pelo script: `b14022a4d2b02a35eaa85e0536168039c80c0b17624e894776890ed73a5e66a2`. `sql_statements.php`: `fda611b6…` (= round4).

| Item | Resultado | Arquivo bruto |
|---|---|---|
| PHPStan nível 4 (php8.3, fase user) | **FAIL**: 2 erros pré-existentes (`license_online.php:130`, `sql_statements.php:111`); PHPSTAN_EXIT=1 | `1_phpstan_level4.out` |
| Suíte completa (root, php8.3) | lint 219/219 **PASS**; testes 133/133 **PASS**; PHPStan do runner **FAIL** (3: os 2 acima + `bin/fncontrol-verify-customers.php:7`); Pest **SKIP**; `RESULT: FAILED — phpstan`; SUITE_EXIT=1 | `2_run_tests_full.out` |
| Update Engine em MariaDB 11.8.6 | **PASS** 22/22; UE_MARIADB_EXIT=0 | `3_ue_mariadb_full.out` |
| Executor B25 em MariaDB 11.8.6 | **PASS** 51/51; B25_CHECK_EXIT=0 | `4_b25_mariadb_full.out` |
| SQL dinâmico em MariaDB 11.8.6 | **PASS** (todas as checagens); DYN_CHECK_EXIT=0 | `5_dynamic_sql_mariadb_full.out` |

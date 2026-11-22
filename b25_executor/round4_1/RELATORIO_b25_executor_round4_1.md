# Executor B25 round4.1: casos explícitos de ALTER PACKAGE (só teste)

Data: 2026-11-22 · Autorização: Felipe (08:48 UTC), "alteração somente nos testes".
Estado: **sem alteração funcional do executor.** Aguarda a revisão independente do rev4 e a decisão final do Felipe. Release, deployment e 023 não estão autorizados.

## 1. O que mudou

Mudou um único arquivo: `tests/v170_migration_admin_extended_test.php`, com +8 linhas e 7 casos negativos novos. Cada caso roda em `''`, `NO_BACKSLASH_ESCAPES` e `ANSI_QUOTES`, o que dá **21 verificações novas**:

| Caso | Mensagem esperada |
|---|---|
| `ALTER PACKAGE pk COMPILE` | `indirect execution (ALTER PACKAGE)` |
| `ALTER PACKAGE BODY pk COMPILE` | idem |
| `alter /* x */ package body pk compile` | idem |
| ``ALTER PACKAGE BODY `db`.`pk` COMPILE`` | idem |
| `PREPARE s FROM 'ALTER PACKAGE pk COMPILE'; EXECUTE s;` | idem (via SQL dinâmico) |
| `PREPARE s FROM 'ALTER PACKAGE BODY pk COMPILE'; EXECUTE s;` | idem (via SQL dinâmico) |
| `SET @q = IF(1, 'DO 1', 'ALTER PACKAGE BODY pk COMPILE'); PREPARE s FROM @q; EXECUTE s;` | idem (padrão da 013) |

## 2. Evidências

| Item | Resultado |
|---|---|
| `app/core/sql_statements.php` | **inalterado**, SHA-256 `fda611b652ef2ab02a81a47f0954fc3f042f2a42579cb13c4aaef77b93d24f99` |
| Novo hash do teste | `tests/v170_migration_admin_extended_test.php`: `7122bbb6c14379349bbc5a832e505661f788f517d816d3acd6732ccaf9e9761e` (antes `6e649862…`) |
| Teste estendido | **303 PASS, 0 FAIL** (antes 282): `evidence/v170_migration_admin_extended_test.out` |
| Prova de que o teste fixa o contrato | Numa cópia temporária, tirei `PACKAGE` da expressão regular e rodei o teste: **21 FAIL** (exatamente os casos novos). Saída em `evidence/mutation_check_without_PACKAGE_in_regex.out`. O executor do pacote não foi alterado |
| Suíte completa | lint **216/216**, tests **130/130**, `RESULT: ALL OK`; PHPStan e Pest "not installed (skipped)": `evidence/full_suite_round4_1.out` |
| Manifestos | `manifest_changes_vs_round4.txt` mostra **uma única linha alterada**, a do teste. `manifest_changes_vs_update_engine_round2.txt` traz o acumulado |
| MariaDB | Não repetido, como autorizado. O código é idêntico ao round4, então as evidências do round4 continuam valendo |

## 3. Arquivos

- `round4_1_test_only_vs_round4.diff`: o diff, só no teste.
- `fnctrl_working_copy_sim79_b25_executor_round4_1.zip`: working copy completa. O hash está em `SHA256SUMS.txt`.
- `manifest_before_update_engine_round2.sha256` e `manifest_after_round4_1.sha256`, com as duas diferenças acima.
- O round4 (`b25_executor/round4/`) não foi alterado.

As limitações continuam as mesmas do round4 e dependem de decisão: trigger de instrução única e views com `SQL SECURITY DEFINER`.

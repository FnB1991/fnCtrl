# Executor B25 round4: ALTER PROCEDURE / ALTER FUNCTION no grupo C

Data: 2026-11-22 · Resposta à revisão independente do round3. A tarefa técnica é a mesma, sob a governança do Update Engine.
Estado: **corrigido em cópia de desenvolvimento, aguardando nova revisão e aprovação do Felipe.**
Release, deployment e integração da 023: fora do escopo. Sem refatoração e sem mudança ligada ao PHPStan.

---

## 1. Resumo

| Item | Resultado |
|---|---|
| Lacuna apontada | `ALTER PROCEDURE … SQL SECURITY DEFINER` e `ALTER FUNCTION … SQL SECURITY DEFINER` passavam, direto e via `PREPARE`/`EXECUTE` |
| Correção | `sql_admin_extended_reason()` agora recusa `ALTER PROCEDURE`, `ALTER FUNCTION` e `ALTER PACKAGE`, com qualquer característica (`SQL SECURITY`, `COMMENT`, `MODIFIES SQL DATA`…), pela mensagem `indirect execution (ALTER PROCEDURE\|FUNCTION) is not allowed in a migration` |
| Via SQL dinâmico | Recusado sem código extra: o texto do `PREPARE` passa pela mesma regra, seja literal ou variável no padrão da 013 |
| Mudança de código | `app/core/sql_statements.php`: +4 linhas de regra, 1 linha de comentário (1077 linhas no total) |
| Testes novos | Em `tests/v170_migration_admin_extended_test.php`: **11 formas negativas** (× 3 `sql_mode`) e **4 positivas** (× 2 `sql_mode`). O teste passou de 241 para **282 PASS** |
| Regressão 001–022 + `schema.sql` | **Idêntica** ao splitter do UE R2 (510 instruções, 6 `sql_mode`, texto/índice/linha/sha256) |
| Suíte completa | lint **216/216**, tests **130/130**, `RESULT: ALL OK`. PHPStan e Pest: "not installed (skipped)" |
| MariaDB 10.11.14 descartável | SQL dinâmico 62/62, script da integração 51/51, teste MariaDB do UE 22/22 |
| Fuzz | 3 × 100.000 casos, **0 violações**, com arquivos brutos verificados. O vocabulário passou a incluir `ALTER PROCEDURE`, `ALTER FUNCTION`, `SQL SECURITY` e `VIEW`; 484 casos da semente 20261122 caem na regra nova |
| MariaDB 11.8.6 | **Não executado aqui.** Precisa repetir no WSL com esta versão |

---

## 2. Casos de teste acrescentados

**Recusados** (cada um em `''`, `NO_BACKSLASH_ESCAPES` e `ANSI_QUOTES`):

- `ALTER PROCEDURE p SQL SECURITY DEFINER`
- `ALTER FUNCTION f SQL SECURITY DEFINER`
- `ALTER PROCEDURE p SQL SECURITY INVOKER`
- `ALTER FUNCTION f COMMENT 'x'`
- `` ALTER PROCEDURE `db`.`p` MODIFIES SQL DATA SQL SECURITY DEFINER ``
- `alter /* x */ procedure p sql security definer`
- `/*!50000 ALTER PROCEDURE p SQL SECURITY DEFINER */`
- `SET STATEMENT max_statement_time=1 FOR ALTER FUNCTION f SQL SECURITY DEFINER`
- `PREPARE s FROM 'ALTER PROCEDURE p SQL SECURITY DEFINER'; EXECUTE s;`
- `PREPARE s FROM 'ALTER FUNCTION f SQL SECURITY DEFINER'; EXECUTE s;`
- `SET @q = IF(1, 'DO 1', 'ALTER FUNCTION f SQL SECURITY DEFINER'); PREPARE s FROM @q;`

**Continuam aceitos** (positivos novos):

- `DROP FUNCTION IF EXISTS f`
- `ALTER TABLE procedure_log ADD COLUMN function_name VARCHAR(64)`
- ``ALTER TABLE t ADD COLUMN `procedure` INT``
- `ALTER TABLE t ALTER COLUMN function_name SET DEFAULT 'x'`

Os positivos anteriores (`DROP PROCEDURE`, `DROP EVENT`, `ALTER TABLE users MODIFY role` etc.) e todas as migrações, em 3 `sql_mode`, continuam aceitos.

---

## 3. Limitações conhecidas (dependem de decisão do Felipe; **não tratadas** nesta rodada)

Confirmadas como ainda aceitas em `evidence/open_boundaries_still_accepted.txt`:

1. **Trigger de instrução única com corpo livre.** A gramática fechada vale só para triggers compostos (`BEGIN … END`). O trigger de uma instrução só continua no caminho antigo e aceita corpos como `CALL p()`, `DO SLEEP(10)` e `SET @x = 1`. Já era assim antes do B25, então não é regressão. O `schema.sql` usa essa forma, com `SIGNAL`, nos dois triggers append-only.
   - Possível decisão: aplicar ao trigger de instrução única a mesma gramática do corpo composto (só `SIGNAL '45000'` / `SET NEW.col`).
2. **Views com `SQL SECURITY DEFINER`.** `CREATE VIEW`, `CREATE OR REPLACE … DEFINER=… SQL SECURITY DEFINER VIEW` e `ALTER … VIEW` continuam aceitos. Uma view `SQL SECURITY DEFINER` roda com os privilégios de quem a definiu. Nenhuma migração atual cria views.
   - Possíveis decisões: recusar `DEFINER=` e `SQL SECURITY DEFINER` em views; recusar `ALTER VIEW`; ou recusar views em migrações.

Enquanto essas duas decisões estiverem abertas, **o executor não deve ser descrito como bloqueando todas as formas de execução indireta**.

Outras limitações, iguais às do round3:

- O bloqueio é textual. A proteção definitiva é o usuário de banco da aplicação sem privilégios de administração.
- A leitura do schema `mysql` sem escrita é permitida.
- `TRIM()` × `trim()`, backup sem triggers e 023 estão fora do escopo.

---

## 4. Escopo e hashes

Mudanças em relação ao round3 (`manifest_changes_vs_round3.txt`): só 2 arquivos.

| Arquivo | sha256 round4 |
|---|---|
| `app/core/sql_statements.php` | `fda611b652ef2ab02a81a47f0954fc3f042f2a42579cb13c4aaef77b93d24f99` |
| `tests/v170_migration_admin_extended_test.php` | `6e649862597c9f71195ed035f0ac7b220771663f900bda1537693a4bfa049002` |
| `tests/v161_migration_sql_splitter_test.php` (igual) | `0b1927a12e455559c6a721e38533ab2103a08ebaff5b1b92f92152d7538e1e60` |
| `tests/b25_compound_trigger_splitter_test.php` (igual) | `6ec405981bb09e9c67cd87f0266caefb348ccdd206826931cc23591624b755db` |
| `tests/v170_migration_admin_commands_test.php` (igual) | `029ce8ae75ae888d8c0c704a2ede68613ec070eed551dc48d4ffb372c5da7721` |
| `tests/v170_migration_dynamic_sql_test.php` (igual) | `bfd44517b9823118b0c6c9b367ba198fa1842d0152da2235e2321e9a9106edb5` |

Em relação ao UE R2, só esses 6 arquivos mudaram (`manifest_changes_vs_update_engine_round2.txt`).
Nenhum acesso a produção. Os únicos bancos usados foram servidores MariaDB 10.11 descartáveis. As entregas anteriores (`b25_executor/`, `round2/`, `round3/`) não foram alteradas.

## 5. Arquivos

| Arquivo | Conteúdo |
|---|---|
| `b25_executor_round4_incremental_vs_round3.diff` | só esta correção (2 arquivos, +22/−2) |
| `b25_executor_round4_vs_update_engine_round2.diff` | acumulado contra o UE R2 |
| `fnctrl_working_copy_sim79_b25_executor_round4.zip` | working copy completa (hash em `SHA256SUMS.txt`) |
| `manifest_*.sha256`, `manifest_changes_*.txt` | manifestos |
| `evidence/` | suítes do round3 e do round4; saídas dos 6 testes do executor; regressão; 3 checks MariaDB 10.11; fuzz com resumos, detalhamento e `fuzz_raw/*.jsonl.gz` + `.verify.txt`; `open_boundaries_still_accepted.txt` |
| `tools/` | scripts das evidências, incluindo uma cópia do `b25_executor_mariadb_check.php` da integração (sha `e62e4766…`) |

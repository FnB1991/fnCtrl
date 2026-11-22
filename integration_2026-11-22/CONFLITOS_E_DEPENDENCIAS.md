# FNCTRL — conflitos e dependências (estado atual: consolidado rev4.1, 2026-11-22 09:05 UTC)

## 1. Conflitos de merge

| # | Arquivo | Tipo | Resolução | Prova |
|---|---|---|---|---|
| C1 | `lang/en.php`, `lang/pt.php`, `lang/nl.php` | UE (+42 chaves) e noturno (+21 chaves) acrescentaram um bloco cada no fim do array | União: primeiro o bloco UE, depois o noturno. Nenhuma chave removida ou alterada | `historico/rev1/diffs/lang_merge_resolution.diff`: +22 linhas por idioma, idênticas às do noturno. Conjunto de chaves = união exata; EN/PT/NL iguais; nenhuma duplicata nova (as 116 legadas já existem na rev5) |

Nenhum outro arquivo foi alterado por mais de uma frente. As trocas do executor (round1 → round4.1) atingem só arquivos que o noturno não toca: `sql_statements.php` e os testes `v161`, `b25_compound_trigger_splitter`, `v170_migration_admin_commands`, `v170_migration_dynamic_sql` e `v170_migration_admin_extended`.

Pontos de merge previstos que não viraram conflito: `update-database.php` e `admin_view_action_test.php` (só o UE alterou); a contagem fixa do `v161` (a 023 está fora); `helpers.php` e `public/index.php` (só o noturno alterou).

## 2. Dependências

| # | Dependência | Estado atual | Bloqueia |
|---|---|---|---|
| D1 | Executor B25 round4 + round4.1 (fecha `ALTER PROCEDURE/FUNCTION/PACKAGE`, inclusive via SQL dinâmico; round4.1 só acrescenta casos de `ALTER PACKAGE`/`ALTER PACKAGE BODY` ao teste) | Integrado no rev4.1 e testado (sandbox + WSL PHP 8.3.37/MariaDB 11.8.6 sobre o ZIP rev4.1). Felipe, 08:55: round4 aceito nesta etapa, round4.1 aprovado como complemento de testes. Falta a **validação final do consolidado** | Aprovação final do consolidado |
| D2 | Decisões de escopo do executor: triggers de instrução única (corpos `CALL`/`DO`/`SET @x` aceitos) e views com `SQL SECURITY` | Registradas como limitações, fora do escopo desta rodada (decisão do Felipe, 08:39). Não são regressão | Declarar que o executor bloqueia toda execução indireta |
| D3 | Migração da Opção A (nova 023). A proposta atual `overnight/b25_proposta/023_history_ip_retention.sql` NÃO está aprovada e não está no consolidado | Não autorizada; decisão separada da aprovação do executor | Resolver o F5. Quando existir, muda as contagens fixas do `v161` (23→24) e do `v170` admin (24 arquivos → 25) |
| D4 | Risco F5 (já existe na produção): a limpeza de IP de 90 dias é rejeitada pelo trigger atual | Comprovado em MariaDB 10.11 e 11.8.6 (rev4 e rev4.1) | Promessa de privacidade |
| D5 | Backup B+ altera `migration_backup()` (`migrations.php`) e `update_verify_db_backup()` (`system_updates.php`). Os dois são idênticos à R2 no consolidado (`b8c6ee15…`, `aa50976d…`), sem conflito de arquivo | Spec rev3.1 tecnicamente preparada (outra frente). Implementação **não autorizada** | — |
| D6 | B+ × B25: o inventário e a verificação do B+ devem comparar a tupla completa, incluindo o corpo literal (rev3.1). Os testes do B+ devem cobrir os triggers de linha única (`schema.sql:82-83`) e o trigger composto (fixture B25 / futura Opção A) | Preparado como especificação | Testes do B+ |
| D7 | PHPStan: 3 achados pré-existentes | `license_online.php` e `fncontrol-verify-customers.php`: tarefas separadas. `sql_statements.php:111` (rev4.1): depois de fechar o B25. Sem baseline | `RESULT: ALL OK` com PHPStan |
| D8 | Docs (`CLAUDE.md` §11, `FNCTRL_PROJECT_CONTEXT.md` §7), changelog, `VERSION` | Não tocados | Release |
| D9 | Noturno ainda aberto: B26/B27 (regras de impressão, autofocus do leitor) | Fora desta integração | — |

## 3. Ordem
1. Validação final do consolidado rev4.1 pelo Felipe. O pacote está completo: integração, sandbox e WSL com PHP 8.3.37 + MariaDB 11.8.6 sobre o ZIP rev4.1, com as saídas brutas.
2. Decisão do Felipe sobre o consolidado (o executor round4 já foi aceito nesta etapa).
3. Decisões D2 e D7 (podem correr em paralelo).
4. Só depois de aprovar o executor: migração da Opção A, com teste em MariaDB.
5. Backup B+, a partir do consolidado aprovado e com autorização explícita.

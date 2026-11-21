# fnControl v1.2.7-pl7 — Etapa 2

- **Version:** `1.2.7-pl7`
- **Requires:** `1.2.7-pl6`
- **Migration:** nenhuma
- **Base source:** `fnControl_source_v1.2.7-pl6.zip`
- **Base SHA-256:** `cf196c3bda9431c951fcdafefd109c8a01c3c3e2615198f654e3718e714c3f4e`

## Escopo

Entrega os itens 3, 4, 5, 6 e 8 da SPEC v1.2.7. A migração 021 e os dados existentes são preservados; nenhuma migração nova é incluída.

### Item 3 — Verificação OSM em massa

- CLI `bin/fncontrol-verify-customers.php`, com `--limit`, `--after`, `--dry-run` e `--help`.
- Lock compartilhado em `storage/verification/bulk.lock`; a execução web usa o mesmo lock.
- A verificação respeita `customer_bulk_verify`, `customer_reverify_days`, o throttle e a pausa Nominatim já existentes.
- Botão **Verificar todos agora** na página de revisão, com processamento em lotes de cinco e progresso.
- Sugestões divergentes são colocadas na fila. O endereço não é alterado automaticamente.
- Registros sem resultado viram `address_not_found`; falhas contam como falhas. A confirmação positiva atualiza os campos de verificação.
- A execução é sempre explícita; instalação ou carregamento de página não inicia consultas OSM.

### Item 4 — Fila de revisão

- Nova página `customers-review`, visível somente a quem tem `customers.review` (Admin).
- Lista de avisos, sugestões e possíveis duplicidades, com filtros por status e tipo.
- Ações individuais e em lote para aplicar sugestões e recusar itens.
- Sugestões recusadas não reaparecem: a chave única e o hash estável excluem os metadados variáveis de verificação.
- `duplicate_suspect` não pode sobrescrever dados do cliente; deve seguir pelo fluxo de junção.

### Item 5 — Junção manual

- Prévia obrigatória mostrando os dois clientes antes da confirmação.
- Transação com bloqueio das linhas de clientes.
- Atualiza somente `shipments.customer_id` para o cliente de destino e desativa o cliente de origem.
- **Não altera** `shipments.company`, endereço ou qualquer snapshot histórico do envio.
- Registra os eventos de junção no Histórico e resolve itens abertos relacionados.

### Item 6 — Origem automática e desfazer seguro

- Normalizações automáticas gravam evento `Customer address normalized` com `source=auto` e before/after completos.
- Verificações em massa também registram eventos com `source=auto`.
- Histórico oferece **Desfazer** apenas para eventos automáticos elegíveis.
- O desfazer bloqueia a linha, compara o estado atual com o `after` registrado e recusa a operação se o cliente tiver mudado desde então.
- O desfazer cria um novo evento no Histórico; não apaga nem altera o evento original.

### Item 8 — Exportação e importação CSV por ID

- Exportação inclui `ID`, dados do cliente, `Status`, `Verified At` e `Verified Source`.
- Importação exige a coluna `ID`, valida IDs e duplicidades, e prepara uma prévia.
- Nenhum dado é alterado durante a prévia.
- A gravação só acontece após confirmação; cada cliente atualizado recebe evento before/after no Histórico.
- CSV mantém proteção contra fórmulas em células.

## Regras adicionais aplicadas

- `db_column_exists()` usa somente `information_schema.COLUMNS`; não executa `SHOW` como fallback.
- Verificação de existência de `customer_review_items` usa `information_schema.TABLES`.
- Nenhum comando `SHOW` contém placeholder.
- Tabelas novas seguem o padrão de listas: títulos e conteúdo à esquerda, coluna **Ações** à direita e larguras somando 100% em `@media(min-width:900px)`.
- CSS e JavaScript ficam em arquivos externos. Não foram adicionados handlers inline.

## Arquivos criados

- `app/views/customer-review.php`
- `public/assets/customer-review.js`
- `bin/fncontrol-verify-customers.php`
- `tests/v127pl7_customer_quality_stage2_test.php`
- `tests/v127pl7_customer_review_render_test.php`
- `PATCH_v1.2.7-pl7.md`
- `CHANGELOG_v1.2.7-pl7.md`

## Arquivos alterados

- `VERSION`
- `app/core/customer_quality.php`
- `app/core/helpers.php`
- `app/core/render.php`
- `app/views/customers.php`
- `app/views/history.php`
- `public/index.php`
- `public/assets/app.css`
- `lang/en.php`
- `lang/pt.php`
- `lang/nl.php`
- `tests/address_normalization_test.php`
- `tests/alpha5_static_test.php`
- `tests/v125_customer_and_layout_test.php`
- `tests/v127pl1_db_column_exists_test.php`

## Migrações SQL

Nenhuma. `manifest.json` declara `migrations: []`.

## Testes executados

- `php -l` em 135 arquivos PHP: **135 aprovados**.
- Suíte PHP em `tests/*.php`: **75 aprovados, 0 falhas**.
- `v127pl7_customer_quality_stage2_test.php`: **16 verificações aprovadas**.
- `v127pl7_customer_review_render_test.php`: página da fila renderizada com toolbar, tabela e JavaScript externo.
- `v126pl5_protected_user_test.php`: **11 verificações aprovadas**.
- `csp_inline_handlers_test.php`: aprovado.
- `v127pl1_db_column_exists_test.php`: **6/6**, incluindo uso exclusivo de `information_schema`.
- Testes de integração com MariaDB/serviços OSM reais não foram executados neste ambiente. A etapa não contém SQL de migração; o comportamento externo OSM depende do serviço e deve ser validado em homologação.

## Como testar em homologação

1. Confirmar produção/homologação em `1.2.7-pl6` e fazer backup.
2. Instalar o ZIP `1.2.7-pl7` pelo atualizador. Não há migration.
3. Entrar como Admin e abrir **Clientes → Revisão**.
4. Clicar **Verificar todos agora**; acompanhar o progresso. Confirmar que diferenças entram na fila e não alteram automaticamente o cadastro.
5. Aplicar e recusar sugestões individuais e em lote. Confirmar que itens recusados não voltam a aparecer com a mesma sugestão.
6. Abrir uma suspeita de duplicidade, gerar prévia e confirmar a junção. Verificar que `shipments.customer_id` mudou, mas os snapshots (`company`, `street`, `postcode_city`, `country`, `country_iso`) continuam iguais.
7. Editar um cliente que gere normalização automática. No Histórico, confirmar `source=auto`, before/after e testar **Desfazer**. Alterar o cliente novamente antes de desfazer outro evento e confirmar que o sistema recusa o desfazer por conflito.
8. Exportar CSV; confirmar as colunas ID e Verified. Importar por ID, validar a prévia e cancelar para confirmar que nenhum dado mudou. Repetir e confirmar a importação.
9. Testar a CLI: `php bin/fncontrol-verify-customers.php --help`; depois executar `--dry-run` em homologação.

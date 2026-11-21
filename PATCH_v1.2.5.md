# fnControl v1.2.5 — Patch incremental

**Requires:** `1.2.4-pl2`  
**Version:** `1.2.5`  
**Migration:** `019_shipment_recorded_by.sql`  
**Package:** `fnControl_patch_v1.2.5.zip`

## 1. Correção de envios carregados

- O botão **Corrigir** aparece somente quando `cmr_status='Printed'`, `loading_status<>'Loaded'` e o usuário tem `shipments.correct`. A exceção anterior para Admin foi removida tanto da lista quanto do detalhe.
- Um GET direto para `?p=new&edit=<SH carregado>` retorna `err_loaded_correct`; SH cancelado continua retornando `err_cancelled_correct`.
- A resposta parcial HTTP 409 e o flash/redirect usam a mensagem traduzida correta. Reimprimir, Histórico e Cancelar para Admin continuam disponíveis em envios carregados.

## 2. Dashboard — Envios recentes

- O bloco agora está dentro de um card.
- Desktop usa colunas fixas `150px minmax(0,1fr) 110px 170px`; cliente começa sempre no mesmo eixo, tem reticências e `title`; status fica à esquerda e a quantidade à direita.
- Mobile apresenta duas linhas por item: SH + status; cliente + paletes/caixas.
- A quantidade de paletes usa `pallet_unit_one`/`pallet_unit_many`, por exemplo `1 palete · 1 caixa` e `6 paletes · 101 caixas`.

## 3. Lista de Envios — ações

- Nenhum hover de Corrigir ou ⋯ adiciona transformação, padding, dimensões ou z-index.
- O cabeçalho Ações fica alinhado à direita. O menu continua abrindo por clique e mantém o `title` Mais ações.

## 4. Responsável e auditoria

### Criação de CMR

- Admin recebe o select **Responsável**, com todos os usuários ativos (`login · nome`) e o próprio Admin selecionado inicialmente.
- O select aparece somente ao criar; na correção, o responsável original não muda.
- No servidor, Admin só pode selecionar login existente e ativo. Qualquer valor `responsible` enviado por não Admin é ignorado.
- `printed_by` recebe o responsável; `printed_recorded_by` recebe o login autenticado que registrou a operação.

### Carregamento

- Admin recebe **Carregado por** no diálogo Carregar e no formulário de carregamento do detalhe. O padrão é o próprio Admin.
- `mark_loaded()` valida novamente o usuário responsável no servidor. Não Admin continua gravando seu próprio login, ignorando valores forjados.
- `loaded_by` recebe o responsável; `loaded_recorded_by` recebe o login autenticado que registrou o carregamento.
- O `user_login` do evento de histórico continua sendo o usuário autenticado. Quando responsável e registrador diferem, o histórico e o detalhe mostram a anotação traduzida.

### Compatibilidade durante a migração

O código não pressupõe que as colunas novas já existam. `db_column_exists()` verifica cada coluna opcional; INSERT/UPDATE só incluem a coluna correspondente quando ela está presente. As views usam acesso tolerante (`??`) aos valores. Se a migração 019 falhar, as telas e os fluxos existentes continuam funcionando sem tentar consultar diretamente uma coluna ausente.

## 5. Migração 019

Arquivo: `sql/migrations/019_shipment_recorded_by.sql`.

A migração contém somente dois `ALTER TABLE ... ADD COLUMN IF NOT EXISTS` e um `UPDATE`. Não contém `SELECT`, não depende de hooks PHP e pode ser executada novamente: as colunas usam `IF NOT EXISTS` e o `UPDATE` só atinge nomes ainda fora do padrão.

```sql
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS printed_recorded_by VARCHAR(64) NULL AFTER printed_by;
ALTER TABLE shipments ADD COLUMN IF NOT EXISTS loaded_recorded_by VARCHAR(64) NULL AFTER loaded_by;
UPDATE customers SET company=REGEXP_REPLACE(REGEXP_REPLACE(company,'\\s+,',','),',(?=\\S)',', ') WHERE company REGEXP '\\s,|,[^ ]';
```

### Pré-visualização somente leitura — executar em produção antes de instalar

A expressão que calcula `company_nova` é a mesma expressão usada no `UPDATE` da migração. Esta consulta não altera dados:

```sql
SELECT
    company AS company_atual,
    REGEXP_REPLACE(REGEXP_REPLACE(company,'\\s+,',','),',(?=\\S)',', ') AS company_nova
FROM customers
WHERE company REGEXP '\\s,|,[^ ]'
ORDER BY company;
```

Revise `company_atual` e `company_nova`. Se qualquer resultado não estiver correto, não instale ainda; envie os exemplos para ajustar a expressão. O SQL de migração não altera snapshots já gravados em `shipments`.

**Observação:** a regex não foi executada contra um MariaDB 11.8 neste ambiente. A pré-visualização acima é fornecida para validação read-only na sua produção, antes da instalação.

## 6. Clientes e Transportadoras

- Desktop (`@media(min-width:900px)`) usa `table-layout:fixed` e larguras que somam 100%.
- Clientes: Empresa 22%, Rua 24%, CEP/cidade 16%, País 11%, ISO 5%, Status 7%, Ações 15%.
- Transportadoras: Nome 18%, Contato 12%, Telefone 13%, E-mail 17%, Observações 18%, Ativo 6%, Ações 16%.
- Células de texto quebram palavras longas; telefone não quebra no desktop; e-mail usa reticências e `title`.
- Ações usam `.row-actions`; botões ficam na mesma linha, com larguras compactas fixas no desktop e cabeçalho alinhado à direita. Células permanecem `td` normais, nunca `display:flex`.
- Filtros usam barra flexível com campos `flex:1 1 220px` e botão sem crescimento.

## 7. Banco de dados, configurações e detalhe

- Menu, título e rótulo da permissão passam a mostrar **Database** / **Banco de dados**. A rota `p=update-database` e a chave de permissão `admin.database` permanecem iguais.
- O default de `cmr_scale_y` passa de `1.02` para `1.00`; o texto do campo foi atualizado em EN/PT/NL. O default de `cmr_copies` passa de `4` para `1`. Valores já salvos no banco não são modificados.
- Detalhe do envio usa grid de definição: rótulo pequeno em cima, valor embaixo; duas colunas no desktop e uma no mobile. Motivo do cancelamento só aparece em envios cancelados; Registrado em só aparece quando há valor.
- Criado por e Carregado por mostram o responsável e, quando diferente, acrescentam `(registrado por ...)` no idioma atual.
- A normalização de vírgulas aplicada a rua/CEP-cidade também passa a ser aplicada ao nome da empresa no salvamento e na importação CSV. Não altera snapshots antigos.
- Cabeçalho da lista de Envios usa `Pal. · Qty` / `Pal. · Qtd` / `Pal. · Aantal`, com `title` contendo o rótulo completo.

## 8. Novos textos EN / PT / NL

| Chave | EN | PT | NL |
|---|---|---|---|
| `responsible` | Responsible | Responsável | Verantwoordelijke |
| `recorded_by_suffix` | (recorded by {user}) | (registrado por {user}) | (geregistreerd door {user}) |
| `history_responsibility_detail` | Responsible: {responsible} (recorded by {recorded_by}) | Responsável: {responsible} (registrado por {recorded_by}) | Verantwoordelijke: {responsible} (geregistreerd door {recorded_by}) |
| `err_responsible_invalid` | The selected responsible user does not exist or is inactive. | O usuário responsável selecionado não existe ou está inativo. | De geselecteerde verantwoordelijke bestaat niet of is inactief. |
| `event_system_update_started` | System update started | Atualização iniciada | Systeemupdate gestart |
| `event_system_update_applied` | System update applied | Atualização aplicada | Systeemupdate toegepast |
| `history_loading_registered` | Loading registered | Carregamento registrado | Laden geregistreerd |
| `event_2fa_enabled` | Two-factor authentication enabled | Autenticação de dois fatores ativada | Tweestapsverificatie ingeschakeld |
| `event_2fa_disabled` | Two-factor authentication disabled | Autenticação de dois fatores desativada | Tweestapsverificatie uitgeschakeld |
| `event_trusted_device_removed` | Trusted device removed | Dispositivo confiável removido | Vertrouwd apparaat verwijderd |
| `event_all_trusted_devices_removed` | All trusted devices removed | Todos os dispositivos confiáveis removidos | Alle vertrouwde apparaten verwijderd |
| `event_customer_address_normalized` | Customer address normalized | Endereço do cliente normalizado | Klantadres genormaliseerd |
| `event_shipment_loaded` | Shipment loaded | Envio carregado | Zending geladen |
| `pallets_qty_short` | Pal. · Qty | Pal. · Qtd | Pal. · Aantal |
| `event_system_update_migration_failed` | System update migration failed | Falha na migração da atualização | Migratie van systeemupdate mislukt |
| `event_system_update_failed` | System update failed | Falha na atualização | Systeemupdate mislukt |
| `event_system_update_rolled_back` | System update rolled back | Atualização revertida | Systeemupdate teruggedraaid |
| `event_system_update_maintenance_disabled` | Maintenance mode disabled | Modo de manutenção desativado | Onderhoudsmodus uitgeschakeld |

Também foram atualizados os textos existentes `update_database`, `admin_database`, `perm_admin_database` e `scale_y` para o novo rótulo/padrão em EN/PT/NL. `loaded_by` já existia e foi reutilizado.

## 9. Eventos de histórico que ganharam tradução

- `System update started`
- `System update applied`
- `System update migration_failed`
- `System update failed`
- `System update rolled back`
- `System update maintenance_disabled`
- `2FA enabled`
- `2FA disabled`
- `Trusted device removed`
- `All trusted devices removed`
- `Customer address normalized`
- `Shipment loaded`

O detalhe `Loading registered` também passou a ser traduzido. O teste `v125_history_events_test.php` verifica os eventos emitidos pelo código e as chaves EN/PT/NL.

## 10. Testes executados

- PHP lint: todos os arquivos PHP de `app/`, `public/`, `lang/` e `tests/` passaram.
- Suíte PHP: **51/51 testes passaram**, incluindo CSP, contrato da migração, validação de responsáveis, cobertura de eventos, normalização e integridade de colunas.
- Chromium: ações de Envios 60/60 visíveis e clicáveis em 1280/1366/1920 px.
- Chromium: carregamento mobile 390 px e desktop 1280 px passaram.
- Chromium: Clientes/Transportadoras passaram em 1280/1568 px; ações não empilham, ficam dentro da célula e alinhadas; mobile 390 px sem overflow horizontal.
- Smoke test do topbar passou em 390/768/1280 px.
- `manifest_zip_test.py`: **PASS** — 31 arquivos de payload declarados e SHA-256 verificado; `manifest.json` é a única exceção por não poder conter o próprio hash.

**Nota de baseline:** `admin_responsive_browser_test.py` também falha na base 1.2.4-pl2 com a mesma asserção de espaçamento do menu em 768 px (`en`, métrica entre a segunda e a terceira opção). Foi reproduzido sem alterações na base e não é introduzido por este patch.

## 11. Contrato do pacote

- `requires`: `1.2.4-pl2`
- `version`: `1.2.5`
- `migrations`: `019_shipment_recorded_by.sql`
- Patch incremental: somente arquivos alterados/novos, testes e metadados.
- Sem `config.php`, `storage/`, `install.lock` ou `public/install/`.
- CSP sem script inline ou atributos `on*=`.

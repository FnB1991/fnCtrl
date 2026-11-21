# PATCH v1.0.13

- Versão anterior: `1.0.12`
- Nova versão: `1.0.13`
- `manifest.json`: `requires: 1.0.12`; `delete: []`; `migrations: ["011_user_permissions.sql"]`.
- Migração: `sql/migrations/011_user_permissions.sql` (CREATE TABLE IF NOT EXISTS). O Atualizador deve aplicá-la após instalar os arquivos.
- ZIP incremental com caminhos relativos diretamente na raiz, sem pasta externa.

## Arquivos incluídos no patch

- `CHANGELOG.md`
- `CHECKSUMS.sha256`
- `PATCH_v1.0.13.md`
- `VERSION`
- `app/core/auth.php`
- `app/core/bootstrap.php`
- `app/core/documents.php`
- `app/core/helpers.php`
- `app/core/migrations.php`
- `app/core/render.php`
- `app/core/shipments.php`
- `app/core/system_updates.php`
- `app/views/carriers.php`
- `app/views/customers.php`
- `app/views/dashboard.php`
- `app/views/detail.php`
- `app/views/history.php`
- `app/views/integrity.php`
- `app/views/label-test.php`
- `app/views/loading.php`
- `app/views/new.php`
- `app/views/settings.php`
- `app/views/shipments.php`
- `app/views/system-update.php`
- `app/views/update-database.php`
- `app/views/users.php`
- `lang/en.php`
- `lang/nl.php`
- `lang/pt.php`
- `manifest.json`
- `public/assets/app.css`
- `public/assets/app.js`
- `public/index.php`
- `public/install/index.php`
- `sql/migrations/011_user_permissions.sql`
- `sql/schema.sql`

## Resumo das alterações

- `app/core/auth.php`: catálogo, padrões por papel, `can()` com cache e dependências, `require_perm()` com resposta 403. Removidos os usos de `require_role()`.
- `sql/migrations/011_user_permissions.sql`: tabela `user_permissions` com PK composta e FK para `users` com `ON DELETE CASCADE`.
- `sql/schema.sql` e `public/install/index.php`: tabela incluída no schema consolidado e migrações 001–011 registradas em instalação nova.
- `app/views/users.php`: permissões agrupadas por módulo, Admin não editável, botão de padrão do papel, confirmação de troca de papel, selo Personalizado e registro no Histórico com antes/depois.
- `public/index.php` e telas: autorização no servidor para páginas, APIs, carregamento, PDFs, impressão, exportações e POSTs.
- `app/core/shipments.php`, `documents.php`, `helpers.php`, `migrations.php`, `system_updates.php` e telas: mensagens de erro com `t()` e chaves en/pt/nl.
- `app/core/render.php`, `lang/*.php`, `public/assets/app.css`: menu Administração com rótulos/ícones distintos, títulos iguais aos rótulos, tooltip/aria-label, menu Mais, seletor `EN · PT · NL`.
- `public/assets/app.js`: não cria formulário/botão de confirmação de carregamento para usuários sem `loading.confirm`.

## Rotas de `public/index.php` e permissões exigidas

| Rota | Permissão/controle no servidor |
|---|---|
| `dashboard` | dashboard.view |
| `new` | shipments.create; shipments.correct quando ?edit está presente |
| `shipments` | shipments.view; POST cancel=shipments.cancel; loaded=loading.confirm; revert=loading.confirm |
| `loading` | loading.view; POST=loading.confirm |
| `customers` | customers.view; POST/import=customers.edit; CSV export=customers.view |
| `carriers` | carriers.view; POST/import=carriers.edit; CSV export=carriers.view |
| `users` | admin.users |
| `settings` | admin.settings |
| `history` | history.view |
| `password` | sessão autenticada (require_login) |
| `update-database` | admin.database |
| `system-update` | admin.updates |
| `integrity` | admin.integrity |
| `label-test` | admin.label_test |
| `detail` | shipments.view; POST loaded=loading.confirm; cancel=shipments.cancel |
| `view` | alias de shipments: shipments.view |
| `api-customers` | customers.view |
| `loading-data` | loading.view |
| `print-cmr / print-labels` | shipments.print |
| `pdf-cmr / pdf-labels` | shipments.print |
| `both` | shipments.print |
| `print-event (POST)` | shipments.print + CSRF |
| `calibration` | admin.settings |
| `pdf-label-test / label-test-pdf` | admin.label_test |
| `download-backup` | admin.database |
| `keepalive / session-status` | sessão autenticada (require_login) |
| `rota inexistente` | not-found; sem acesso a dados |

As permissões de impressão/correção/cancelamento exigem `shipments.view`; `customers.edit` exige `customers.view`; `carriers.edit` exige `carriers.view`; `loading.confirm` exige `loading.view`. Essas dependências são aplicadas por `can()` no servidor, não apenas pela interface.

## Padrões e segurança

- Admin: todas as permissões sempre concedidas e não editáveis.
- Operador: todas, exceto `admin.*`, por padrão.
- Visualizador: somente `dashboard.view`, por padrão. Ausência de linha em `user_permissions` significa herdar o padrão do papel.
- Exceções por usuário podem liberar ou bloquear permissões, inclusive módulos administrativos delegáveis.
- Um usuário Admin não pode editar suas próprias permissões nem as permissões de outro usuário com papel Admin.
- A interface marca dependências automaticamente; `can()` também as verifica no servidor.

## Verificações executadas

| Teste | Resultado |
|---|---|
| `php -l` em todos os arquivos PHP do pacote | **APROVADO** — 48 arquivos, sem erros |
| `node --check public/assets/app.js` | **APROVADO** |
| Formulários HTML `method="post"` com CSRF | **APROVADO** — 32 formulários; nenhum sem token |
| Chaves de permissões/menu em `lang/en.php`, `pt.php`, `nl.php` | **APROVADO** — chaves presentes; 7 rótulos de Administração distintos por idioma |
| Chamadas de `require_role()` no código | **APROVADO** — nenhuma chamada restante |
| Hash SHA-256 de cada arquivo do manifest com `sha256sum` | **APROVADO** — listado no procedimento de empacotamento |
| `CHECKSUMS.sha256` da versão completa | **APROVADO** — hashes recalculados |

## Testes pendentes de validação externa

- **PENDENTE — validação externa:** executar `update_manifest()` / `update_validate()` com `ZipArchive` no próprio servidor.
- **PENDENTE — validação externa:** executar a migração 011 em MariaDB.
- **PENDENTE — validação externa:** testes de permissões rota a rota com sessões reais e usuários dos três papéis.

### Casos de teste de permissões

1. Visualizador sem `shipments.view`: `?p=shipments` e PDF devem responder 403.
2. Liberar `shipments.view`: Visualizador vê lista e detalhe; não vê imprimir/corrigir/cancelar; chamada direta da URL do PDF deve responder 403.
3. Operador com `loading.confirm` negada: botão de marcar carregado não aparece e POST direto deve responder 403.
4. Admin não consegue remover as próprias permissões; o papel Admin sempre mantém acesso total.
5. Menu correto nos três idiomas, com sete nomes e sete ícones distintos.

## Ambiente e limites dos testes

- PHP usado para lint nesta sessão: `8.4.24`. O servidor informado pelo usuário é PHP 8.5.12; não foi possível executar o lint diretamente nessa instalação.
- Não foi executado MariaDB nem sessão web real nesta sessão. Os testes acima foram marcados como pendentes quando exigem essas dependências.
- Nenhum backup de produção, banco de produção ou dado real foi modificado.


## Complemento — correção de Integridade (mesmo v1.0.13)

- `app/core/system_updates.php`: adicionada a função única `integrity_ignored(string $path): bool`; `update_integrity_baseline()` usa essa função para não gravar arquivos ignorados na referência.
- `app/views/integrity.php`: a leitura da referência antiga também filtra os caminhos ignorados, corrigindo instalações que já receberam uma referência contendo esses caminhos; a varredura atual usa a mesma função.
- Arquivos ignorados não aparecem como Faltando/Extra nem entram na contagem de arquivos conferidos. São exibidos somente em um bloco recolhido com a contagem e a lista.
- Quando não há alterações, faltas ou extras reais, o resumo mostra “Todos os X arquivos conferem com a versão 1.0.13”.
- `lang/en.php`, `lang/pt.php`, `lang/nl.php`: adicionadas traduções para o resumo de integridade e para ausência de referência.
- `CHECKSUMS.sha256`: regenerado para a árvore completa v1.0.13 (94 arquivos em app/, public/ e lang/).

### Verificações deste complemento

- `php -l`: aprovado nos arquivos PHP alterados; também foi executado em todos os PHP de `app/`, `public/` e `lang/` da árvore completa.
- `sha256sum`: hashes de todos os arquivos declarados no manifest conferidos após a montagem do ZIP.
- Comparação visual/funcional na página Integridade com baseline legado: pendente de homologação em ambiente com a aplicação e os arquivos de produção.
- Validação do ZIP por `update_manifest()`/`update_validate()` com `ZipArchive`: PENDENTE — validação externa.
- Não foi executada migração SQL adicional; este complemento não altera o manifest de migrações (continua `011_user_permissions.sql`).

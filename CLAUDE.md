# fnControl — manual de engenharia
Sistema de CMR, etiquetas de palete e doca de carregamento.
PHP (>= 8.3) + MariaDB 11.8 em CloudPanel. Sem framework e sem autoload.
> A aprovação deste documento não descongela o atualizador, não autoriza
> alterações no banco e não inicia nenhuma implementação. É a aprovação
> das regras de engenharia e governança do FNCTRL.
## 1. Identidade e arquitetura
- Sem framework e sem autoload — decisão deliberada, não dívida.
- Não propor Composer, PSR-4, DI container, ORM ou camada de abstração
  sem aprovação explícita.
- Bibliotecas de terceiros vivem em `app/Lib/` (FPDF, QR).
## 2. Estrutura
Entradas web: `public/index.php` (roteador), `login.php`, `logout.php`,
`privacy.php`, `image.php`.
    public/assets/*.js       JS (CSP script-src 'self') + app.css, fonts/, img/
    public/image.php         serve storage/uploads/* (sem login — ver §5)
    app/core/                núcleo
    app/core/bootstrap.php   carrega 14 arquivos + CSP, fuso, sessão, idioma
    app/core/install.php     só pelo instalador CLI
    app/core/product.php     carregado por require_once, não em bootstrap
    app/core/license*.php    carregados por require_once, não em bootstrap
    app/views/               views (controller + template)
    app/views/partials/      parciais incluídos por views
    app/data/                changelog.php, cmr_field_positions_mm.csv
    app/Lib/                 FPDF, QR
    bin/                     8 CLIs + run-tests.php
    bin/run-tests.php        lint + tests/*.php + PHPStan/Pest se instalados
    bin/fncontrol-install.php instalador (CLI, exige banco vazio)
    storage/                 migrations, secrets, updates, uploads, verification
    sql/migrations/          NNN_snake_case.sql
    sql/schema.sql           esquema base
    tests/                   testes PHP (só *.php rodam na suíte)
    lang/{en,pt,nl}.php      traduções
    VERSION
**Carregamento em `app/core/`:** sem autoload. `bootstrap.php` carrega
14 arquivos; outros entram por `require_once` de onde são usados. Arquivo
novo em `app/core/` exige inclusão explícita. Sem isso, suas funções e
classes não estarão disponíveis; o problema normalmente aparecerá quando
o código tentar utilizá-las.
## 3. Padrões de PHP
1. **`declare(strict_types=1)`** na primeira linha de todo arquivo novo.
   Efeito por **arquivo chamador**: função nova corretamente tipada sofre
   coerção se chamada por arquivo legado sem `strict_types`. Converter
   na borda: `(string)($_POST['x'] ?? '')`.
   **Em arquivos existentes:**
   - Se já usam `strict_types`: preservar.
   - Se legados e **sem** `strict_types`: avaliar o impacto antes de
     adicionar. A diretiva pode mudar o comportamento de chamadas feitas
     **por aquele arquivo** — não apenas do que ele declara.
   - Se a alteração puder mudar a coerção de tipos, incluir essa mudança
     no plano técnico e nos testes.
2. **Tipagem forte:** parâmetros e retorno tipados (`: void`, `: never`,
   `: ?array`). Propriedades tipadas. Evitar `mixed` quando há tipo melhor.
3. **PSR-12 em código novo, sem reformatar legado em massa.** Testes
   procuram trechos exatos e quebrariam. Ao tocar função antiga: PSR-12
   no trecho novo, o resto fica como está.
4. **Composição em vez de herança.** Funções pequenas; dependências
   recebidas explicitamente por parâmetro (`PDO $pdo`) **quando apropriado**.
   O código legado usa padrões variados (inclusive `db()` direto); preservar
   esses padrões ao tocar código existente. Classes novas `final` por
   padrão. Herança só para exceções específicas ou exigência de biblioteca.
## 4. Banco de dados e migrações
- **SQL só com prepared statements nativos** (`ATTR_EMULATE_PREPARES=false`).
  Nunca concatenar entrada no SQL.
- **Acesso a dados:** código novo prefere funções pequenas com `PDO $pdo`
  por parâmetro quando apropriado; preservar o padrão da área ao editar
  código legado. Não introduzir repositório, ORM ou camada de abstração
  sem aprovação.
- **Mecanismo de migração** (`migrations.php:34-73`):
  - Arquivos `sql/migrations/NNN_snake_case.sql`, aplicados em ordem de nome.
  - Registro em `schema_migrations(version, applied_at, checksum)`,
    **após** o arquivo inteiro rodar.
  - **Sem transação por arquivo.** Falha no meio = arquivo sem registro;
    a próxima execução reexecuta o **arquivo inteiro**.
  - Chamado por: página admin "Banco de dados", atualizador, instalador CLI.
  - Checksum é gravado mas **nunca comparado** (item pendente).
  - `migration_journal.php` existe mas **não está ligado ao executor**.
- **Regra de idempotência:**
  - Toda migração nova deve ser **segura para execução repetida, inclusive
    após falha parcial**.
  - Isso pode ser obtido por **operações intrinsecamente idempotentes** ou
    por **verificações explícitas de estado** — a estratégia deve considerar
    o estado parcial deixado por cada etapa e preservar a integridade dos
    dados.
  - **`IF NOT EXISTS`:** usar quando suportado e apropriado. A cláusula,
    isoladamente, **não garante** que a migração seja segura para reexecução.
  - **Migrações legadas com operações que exigem análise específica de
    reexecução** (não alterar sem aprovação):
    - `002_shipment_refs.sql:18` — `DELETE ... WHERE active=0`;
    - `004_loading_status.sql:2` — `MODIFY ENUM`;
    - `009_cmr_carton_unit.sql:5-14` — `UPDATE cmr_fields`.
  - Essas operações **não são automaticamente não idempotentes**; exigem
    análise caso a caso. O problema estrutural é a reexecução integral
    após falha parcial.
- **Execução manual por ambiente:** em produção, só por implantação
  formalmente aprovada, com escopo, backup, plano de execução e validação.
  Não basta existir uma página administrativa que execute migrações.
  Em desenvolvimento, execução manual pode ser autorizada.
## 5. Segurança e permissões
- **Saída HTML:** sempre `h()` — `htmlspecialchars(ENT_QUOTES|ENT_SUBSTITUTE,
  'UTF-8')`. Escape **explícito**, sem escape automático.
- **CSP:** montada em `bootstrap.php:8`. `script-src 'self'`.
  - `csp_enforce=true` (padrão): CSP **aplicada** (bloqueio efetivo).
  - `csp_enforce=false`: CSP em **Report-Only** — reporta violações, **não
    bloqueia**. Modo de transição, não proteção equivalente.
  - Sempre: sem `<script>` inline, sem `onclick=`, sem `style=` inline.
- **CSRF:** `csrf_check()` age **só em POST**, lê **só** `$_POST['_csrf']`,
  `hash_equals`, falha = HTTP 419 + `exit`. `csrf_token()` gera 32 bytes
  em `$_SESSION['_csrf']`.
  - **Todos os handlers POST identificados usam `csrf_check()`.**
  - **Login e logout** também validam CSRF; seguem seu próprio fluxo de
    autenticação sem exigir `require_perm()` convencional.
  - Ordem `csrf_check`/`require_perm` varia por arquivo; padronizar é
    decisão pendente (efeito: 419 vs 403).
  - Não existem webhooks ou endpoints de entrada com autenticação por
    assinatura/token/IP.
- **Permissões:**
  - Catálogo em `permission_catalog()` (`auth.php:186-188`), **22 chaves**
    `area.acao`.
  - Padrões: `permission_default()` (`:189-195`) — admin tudo; `admin.*`
    e `*.export` negados; viewer `dashboard.view`; operator o resto.
  - Dependências: `permission_dependencies()` (`:196-204`).
  - `can()` (`auth.php:215-231`): licença pode retirar (`:218-219`); admin
    passa direto (`:220`); chave fora do catálogo = `false` (`:221`).
  - `require_perm()` (`auth.php:252-260`): chama `require_login()`; falha
    = 403 (JSON se `Accept: application/json`), `exit`.
  - **Chave fora do catálogo = só admin passa.** `customers.review` e
    `customers.merge` usam `require_perm` mas **não estão no catálogo**
    (item pendente).
- **`image.php` pública:** `public/image.php:3` serve `storage/uploads/*`
  **sem autenticação**, só GET, nome filtrado + `finfo` (png, jpeg, svg
  com CSP sandbox). Item pendente de revisão.
- **Uploads:** `finfo` + lista de tipos (logo: PNG/JPEG).
- **JSON:** 4xx = pedido inválido; 5xx = falha temporária; nunca vazar
  mensagem interna.
## 6. Views e frontend
- **Sem template engine, sem `render()`, sem `extract()`.**
- `public/index.php:124-126` faz `require app/views/<rota>.php`.
- **Cada view é controller + template.** Exemplo `carriers.php`: `:3`
  permissão, `:6` POST, `:26` consulta, `:30+` HTML.
- Layout: `page_header()`/`page_footer()` (`render.php:5-44`). Sem
  diretório `layouts/`.
- Parciais em `app/views/partials/`.
- JS em `public/assets/*.js`. Mudança exige teste que **execute** o
  código (`tests/v130pl1_scan_js_runtime_test.php` é o modelo).
- Tela nova/alterada: conferir no navegador alinhamento e sobreposição,
  desktop e celular, antes de entregar.
- **Browser-first para tarefas de interface:** quando a tarefa envolver
  páginas, formulários, fluxos de usuário, erros visuais ou comportamento
  em runtime, usar Claude in Chrome se estiver conectado. Abrir a aplicação
  no navegador, reproduzir o cenário, inspecionar DOM/console/rede quando
  relevante, corrigir a causa no código e repetir o mesmo cenário para
  validar. Não substituir essa verificação por leitura estática quando o
  comportamento real puder ser observado.
- Filtrar logs e console pelo erro ou fluxo investigado; não despejar logs
  completos sem necessidade. Não registrar nem expor credenciais, tokens,
  dados pessoais ou conteúdo privado de sessões autenticadas.
- Claude in Chrome é uma integração pessoal do usuário. Ativação e permissões
  são configuradas pelo usuário com `/chrome`; o repositório não deve tentar
  ativar a extensão por variáveis de ambiente ou configurações compartilhadas.
## 7. Idioma e convenções
- **Código, identificadores, comentários e docblocks:** em **inglês**.
- **Textos de interface:** só em `lang/{en,pt,nl}.php`.
- `t('chave', ['nome' => 'valor'])` só substitui `{nome}`. Nunca `:nome`,
  nunca array posicional. `tests/v127pl21_translation_placeholders_test.php`
  confere.
- Nomes: classes `PascalCase`, métodos `camelCase`, funções `snake_case`.
- Migrações: `NNN_snake_case.sql`. Existem dois prefixos `009` (item
  pendente; não renumerar sem aprovação).
- Testes: `tests/*.php`. Padrões de nome variados; `.py` e `js/` **não**
  rodam na suíte.
- Documentação técnica: preferencialmente em inglês; instruções pessoais
  podem ser em português.
## 8. Testes e qualidade
- **Antes de concluir:** `composer test` (igual a `php bin/run-tests.php`).
  Só concluir com `RESULT: ALL OK`.
- O runner (`bin/run-tests.php`): `php -l` em todo PHP, roda `tests/*.php`,
  e roda PHPStan/Pest **se instalados**.
- **`RESULT: ALL OK` não garante execução de todas as ferramentas.** O
  runner imprime "not installed (skipped)" quando `vendor/bin/phpstan`
  não existe.
  - A entrega deve informar explicitamente **quais ferramentas rodaram
    e quais foram ignoradas por indisponibilidade**.
  - `ALL OK` **não** deve ser apresentado como evidência de execução de
    ferramenta ignorada.
- **PHPStan:** `phpstan.neon`, `level: 4`. Paths: `app/core`, `app/views`,
  `app/data`, `public`, `bin`. `tests/` **não** é analisado. Sem baseline,
  sem `ignoreErrors`. `phpVersion: 80300`.
  - **Alvo nível 6 para código novo:** decisão pendente.
  - Regra provisória: código novo **não piora** o nível atual. Se o
    analisador reclamar, corrija — não adicione `ignore` nem baseline.
## 9. Versionamento
- `VERSION` contém a versão do produto; escrita só por
  `update_write_version()` a partir de `manifest.version`.
- Regras do atualizador (comportamento atual):
  - `version` e `requires` casam com
    `^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$`;
  - `requires == VERSION` atual (igual);
  - `version > VERSION` (downgrade e reinstalação bloqueados, exceto
    `current.'-test'`).
- **SemVer:** MAJOR quebra, MINOR feature compatível, PATCH correção
  compatível.
  - A política SemVer define a **convenção oficial** de versionamento do
    produto.
  - O comportamento atual do atualizador continua limitado às validações
    implementadas em seu código; **não presumir** suporte completo a
    todas as regras da especificação SemVer.
- **`plN`** em `PATCH_vX.Y.Z-plN.md` é identificador interno do patch,
  **não** é SemVer.
- **Changelog:** `app/data/changelog.php`, editado à mão. Fonte oficial
  do que o usuário vê.
- **Histórico:** `plN` antigos **não são renumerados**.
## 10. Processo e papéis
**Papéis — governança do FNCTRL:**
- **Claude Code** — desenvolve, investiga, navega no sistema, corrige e
  apresenta evidências dentro do escopo autorizado. Não decide o roadmap,
  não aprova decisões de produto e não autoriza mudanças de alto risco.
- **ChatGPT** — revisor técnico independente quando a tarefa exigir
  segunda opinião, análise de risco ou revisão de uma mudança relevante.
  A revisão não é uma etapa obrigatória para cada correção pequena.
- **Felipe** — proprietário do FNCTRL. Define objetivos, prioridades e
  limites; decide mudanças de produto e autoriza operações de alto risco.

**Princípio operacional: executar, verificar e informar — sem burocracia
intermediária desnecessária.**

1. Quando Felipe pedir explicitamente para investigar e corrigir um problema,
   isso autoriza Claude Code a reproduzir, diagnosticar, implementar a menor
   correção segura dentro do escopo e testar o resultado. Não é necessário
   parar para apresentar um plano formal antes de cada correção.
2. Durante uma tarefa autorizada, Claude Code pode corrigir problemas
   adicionais diretamente relacionados ao mesmo fluxo, desde que sejam de
   baixo risco, limitados e necessários para a solução. Problemas fora do
   escopo devem ser relatados, não incorporados automaticamente.
3. Para trabalho de médio risco, Claude Code deve manter as alterações
   limitadas, validar impactos e explicar decisões relevantes. Se surgir
   uma mudança de escopo, arquitetura, comportamento de negócio ou dados,
   deve parar nessa parte e pedir autorização.
4. Para trabalho de alto risco — autenticação, autorização, licenças,
   integridade de dados, migrações, infraestrutura, updater, dependências,
   segredos, produção ou alterações irreversíveis — investigar e apresentar
   achados primeiro. Não implementar sem autorização específica de Felipe.
5. Não exigir plano técnico formal, revisão do ChatGPT ou aprovação
   intermediária para bugfix pequeno e reversível dentro de uma tarefa
   explicitamente autorizada.
6. Para mudanças amplas, estruturais, de segurança ou com impacto em dados,
   apresentar plano e riscos antes de implementar. A revisão independente
   deve ser usada quando trouxer valor real.
7. Ao concluir, informar em formato conciso: causa encontrada, arquivos
   alterados, correção realizada, testes executados e resultados, limitações
   e riscos restantes. Não afirmar que algo foi validado se não foi.
8. Se a correção falhar ou criar regressão, investigar e corrigir dentro do
   escopo autorizado. Se a solução exigir ampliar o escopo ou tocar uma área
   protegida, parar e pedir autorização.

**Autonomia não revoga as restrições absolutas da §12 nem as decisões
registradas.** Uma solicitação para corrigir um bug não autoriza mudanças
no updater, produção, release, migrações, dependências ou decisões de
produto fora do escopo solicitado. As exceções de tarefa trivial e tarefa
aprovada em bloco continuam válidas, sem dispensar segurança e testes.

## 11. Entrega, patches e changelog
- Cada mudança sai como `PATCH_vX.Y.Z-plN.md` + `manifest.json`
  (`version`, `requires`, `files` com sha256).
- Instalação pela página **Atualizações**.
- `VERSION` escrito pelo atualizador (§9).
- Mudança visível ao usuário entra em `app/data/changelog.php` (EN/PT/NL).
- Pacote **não deve** levar `config.php`, `storage/`, `install.lock`,
  `public/install/`.
  - Observação: `update_safe_path` (`system_updates.php:12-16`) bloqueia
    os três primeiros; **não bloqueia `public/install/`**. A proteção do
    quarto item é **política de empacotamento**, não garantia técnica.
  - A remoção posterior de `public/install/` pelo atualizador não garante
    que o diretório seja integralmente removido em todos os cenários.
## 12. Restrições absolutas (sem exceção de §10)
**Sem aprovação explícita de Felipe, Claude Code não pode:**
- Adicionar dependência Composer.
- Criar camada de abstração, ORM, repositório, DI container.
- Editar `config.php`, `storage/`, `install.lock`.
- Editar `VERSION` fora de release formalmente aprovada.
- Rodar migração à mão em produção (desenvolvimento conforme §4).
- Alterar `bootstrap.php` sem justificativa técnica e aprovação
  (exceção estreita: `require` para arquivo novo de tarefa já aprovada).
- Mexer no **atualizador** — página Atualizações, `system_updates.php`,
  `update_*`, validação de `manifest.json`, sha256, instalação de patch —
  em tarefa que não seja especificamente sobre o atualizador.
  **Infraestrutura congelada.**
- Reformatar arquivo legado fora das linhas tocadas.
- Adicionar entrada em `phpstan-baseline.neon` ou `ignoreErrors` para
  esconder código novo.
- Dizer "pronto" com teste falhando.
- Apresentar `ALL OK` como prova de ferramenta que foi ignorada (§8).
**Sempre, sem exceção:**
- `declare(strict_types=1)` em **arquivo novo**. Em arquivo legado sem a
  diretiva, avaliar impacto antes de adicionar (§3).
- `csrf_check()` em todo POST + autenticação/autorização conforme contexto.
- `h()` em saída HTML.
- Prepared statement nativo.
- `composer test` com `RESULT: ALL OK` + relato do que rodou/foi ignorado.
- Toda **nova mensagem ou texto ao usuário** existe em EN, PT e NL.
  Alteração de tradução existente mantém as três em sincronia. Mudança
  exclusivamente interna não cria tradução.
- Migração idempotente **analisada** (§4).
## 13. `docs/SPEC.md`
Referência funcional do produto. **Subordinada ao `CLAUDE.md`** nas
regras de engenharia. Diverge do código em pontos conhecidos — por
exemplo `app/Core/` vs `app/core/` — e na convenção de escape: o SPEC
indica `e()`, que no código existe só como wrapper de `h()`
(`app/core/helpers.php:360`), sem chamadas nos diretórios analisados
(`app/core/`, `app/views/` e `public/`); a convenção é `h()` (§5).
Não usar como fonte para nomes de função ou caminho.

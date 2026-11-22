# fnControl — manual de engenharia
Sistema de CMR, etiquetas de palete e doca de carregamento.
PHP (>= 8.3) + MariaDB 11.8 em CloudPanel. Sem framework e sem autoload.
> A aprovação deste documento não descongela o atualizador, não autoriza
> alterações no banco e não inicia nenhuma implementação. É a aprovação
> das regras de engenharia e governança do FNCTRL.
> Revisão 2.1 das instruções de trabalho (refatoração de 2026-11-22): aprovada
> formalmente pelo Product Owner (Felipe) com base no commit `5ba126a`.
> A versão 2.0 aprovada em `FNCTRL_ENGINEERING_DECISIONS.md` permanece como
> registro histórico da versão anterior.
## 1. Identidade e arquitetura
- Sem framework e sem autoload — decisão deliberada, não dívida.
- Não propor Composer, PSR-4, DI container, ORM ou camada de abstração
  sem aprovação explícita.
- Bibliotecas de terceiros vivem em `app/Lib/` (FPDF, QR).
- Requisitos do ambiente PHP declarados em `composer.json` (`require`): `ext-pdo`, `ext-mbstring` e `ext-sodium`. Devem estar disponíveis para executar o projeto.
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
  Composer may be used for existing project scripts and development tooling. Adding, removing or updating dependencies requires explicit approval. Running existing Composer scripts does not constitute authorization to change dependencies.
- O runner (`bin/run-tests.php`): `php -l` em todo PHP, roda `tests/*.php`,
  e roda PHPStan/Pest **se instalados**.
- **`RESULT: ALL OK` não garante execução de todas as ferramentas.** O
  runner imprime "not installed (skipped)" quando `vendor/bin/phpstan`
  não existe.
  - A entrega deve informar explicitamente **quais ferramentas rodaram
    e quais foram ignoradas por indisponibilidade**.
  - `ALL OK` **não** deve ser apresentado como evidência de execução de
    ferramenta ignorada.
- **PHPStan:** dependência de desenvolvimento (`require-dev`: `phpstan/phpstan ^2.3`) já declarada em `composer.json`. Essa presença não autoriza instalar, atualizar nem executar a ferramenta; qualquer uso operacional depende de autorização específica do Product Owner. A dependência existente não deve ser removida.
- **PHPStan (configuração):** `phpstan.neon`, `level: 4`. Paths: `app/core`, `app/views`,
  `app/data`, `public`, `bin`. `tests/` **não** é analisado. Sem baseline,
  sem `ignoreErrors`. `phpVersion: 80300`.
  - **Alvo nível 6 para código novo:** decisão pendente.
  - Regra provisória: código novo **não piora** o nível atual. Se o
    analisador reclamar, corrija — não adicione `ignore` nem baseline.
## 9. Versionamento e releases

**Estado verificado**
- Produção: **1.6.0**, informada pelo proprietário e confirmada no painel do fnAdmin e no rodapé do CMR. O arquivo `VERSION` de produção não foi lido diretamente.
- `VERSION` local: `1.6.0`. Só o atualizador escreve esse arquivo (`update_write_version()`), a partir de `manifest.version`.
- Ambientes de teste são separados da produção. Versão de teste nunca indica versão de produção.
- Assinatura: os pacotes são assinados pelo fnAdmin, módulo separado com a chave U1. Desde 1.4.0-pl6 o fnControl só instala pacotes assinados. Assinatura não é autorização para instalação em produção.
- Atualizador (comportamento atual; não alterado por esta seção):
  - `version` e `requires` casam com `^\d+\.\d+\.\d+(?:-[A-Za-z0-9.-]+)?$`. A regex aceita maiúsculas; a política exige minúsculas (ver "Identificadores de pré-lançamento").
  - `version` deve ser maior que a instalada, pelo `version_compare`, exceto `instalada-test`.
  - `requires` deve ser **exatamente** a versão instalada.
  - Downgrade e reinstalação são bloqueados. Um pacote só instala sobre a versão exatamente anterior que ele declara.

**Formatos**
- `X.Y.Z`: versão estável.
- `X.Y.Z-plN`: correção da série `X.Y.Z`. É o formato da série 1.6.x (ex.: `1.6.0-pl1`, `1.6.0-pl10`). Fica acima de `X.Y.Z` na ordenação e **não é pré-lançamento**. `plN` não é SemVer.
- `X.Y.Z-alpha.N`, `X.Y.Z-beta.N`, `X.Y.Z-rc.N`: pré-lançamentos. Ficam abaixo de `X.Y.Z` e só são usados em ambiente de teste.
- `X.Y.Z-alphaN` (ex.: `1.1.0-alpha1`): formato histórico da série 1.1.0. Não é usado em versões novas.
- Identificadores antigos **não são renumerados**.

**Série 1.6.x e transição para 1.7.0**
- A série 1.6.x segue em `1.6.0-plN` até a publicação estável de `1.7.0`.
- `1.6.0-plN` **não é convertido automaticamente** para `1.6.1`. Qualquer mudança desse tipo exige decisão e documentação específicas.
- Após a publicação estável de `1.7.0`, o formato `-plN` é encerrado. Correções posteriores usam PATCH convencional: `1.7.1`, `1.7.2` etc.
- Pré-lançamentos da 1.7 (`1.7.0-alpha.1`, `beta.N`, `rc.N`) são instalados somente em ambiente de teste.
- Séries são seriais: um ambiente de teste que recebe um pré-lançamento não aceita, depois, pacotes da série anterior pelo atualizador. Para voltar à série anterior, o ambiente de teste é recriado. Correções de produção da 1.6.x devem ser publicadas antes de a 1.7 entrar no ambiente de teste, ou o ambiente é recriado.

**Política SemVer (a partir de 1.7.0)**
- MAJOR: mudança incompatível com versões anteriores, que justifique uma nova versão principal. Uma mudança arquitetural, isoladamente, não exige MAJOR se preservar a compatibilidade. Zera MINOR e PATCH.
- MINOR: funcionalidade nova compatível. Zera PATCH.
- PATCH: correção, segurança ou melhoria compatível.
- Pré-lançamentos seguem a ordem `alpha.1` → `alpha.N` → `beta.1` → `beta.N` → `rc.1` → `rc.N` → versão final. Não se volta a uma fase anterior.
- Recomendar o incremento pelo impacto real das mudanças. Publicar um número é decisão do proprietário.

**Identificadores de pré-lançamento**
- A partir de 1.7.0, usar só `alpha.N`, `beta.N` e `rc.N`, em minúsculas. A numeração começa em 1 e não é reaproveitada.
- Não coexistem `alphaN` e `alpha.N` na mesma base. Para o `version_compare`, `1.7.0-alpha1` e `1.7.0-alpha.1` são equivalentes; só a forma com ponto é publicada.
- Identificadores em maiúsculas (ex.: `-PL1`) passam na regex, mas não são permitidos por esta política. O `version_compare` os trata como anteriores à versão base.
- Não usar build metadata (`+...`).
- Nova forma de identificador só depois de revisar `tests/v160_version_order_test.php`.

**Regras gerais**
1. Não incrementar a versão a cada commit. Agrupar mudanças em release coerente.
2. Nunca inventar número nem reutilizar versão já publicada.
3. Versão de teste nunca é tratada como versão de produção.
4. Declarar explicitamente mudanças incompatíveis e requisitos de migração.
5. Referências de versão, por papel:
   - `manifest.version`: versão de destino do pacote.
   - `manifest.requires`: versão exata instalada que o pacote exige como origem.
   - `PATCH_*`: documentação técnica da versão de destino.
   - `VERSION`: versão atualmente instalada. Após atualização bem-sucedida, deve corresponder ao `manifest.version` do pacote instalado.
   Essa regra não decide se uma mudança entra no changelog (ver "Changelog").
6. Discrepância entre referências de versão: investigar e reportar. Não ajustar para parecer consistente.
7. Sem tag Git, release, push, merge ou deploy sem autorização explícita. Sem alterar `VERSION`, metadados de migração ou artefatos de release sem autorização específica.

**Pré-lançamentos e produção**
- Pré-lançamentos (`alpha`, `beta`, `rc`) são permitidos somente em ambientes de teste, nunca em produção.
- O fnAdmin não deve disponibilizar pré-lançamentos para instalações de produção. Um pacote assinado não está, por isso, aprovado para produção.
- O atualizador não distingue canais (aceita qualquer pacote assinado de versão superior). A separação depende deste processo e da configuração do fnAdmin, que ficam fora deste repositório.

**Changelog**
- Stable releases include conventional versions (X.Y.Z) and historical patch releases (X.Y.Z-plN). Pre-releases (alpha, beta, rc) are excluded from the user-facing changelog.
  - `1.6.0-pl11`: estável, pode receber card.
  - `1.7.0-alpha.1`: pré-lançamento, sem card.
  - `1.7.0`: estável, pode receber card.
- Entram no changelog somente mudanças visíveis ao usuário. Regra histórica da v1.4.0-pl1: versão sem mudança visível não tem card. A ausência de cards das versões 1.4 a 1.6 é intencional.
- Arquivo: `app/data/changelog.php`, em EN/PT/NL.

**Requisitos de instalação**
- `requires` é a versão instalada no ambiente de destino, exatamente como está em `VERSION`.
- Exemplo de série serial: com `1.7.0-alpha.1` instalado num ambiente de teste, um pacote `1.6.0-pl11` é recusado.

**Documentação de release**
- Campos: número; data; status (`alpha`, `beta`, `rc` ou `estável`); novidades; melhorias; correções; segurança; mudanças incompatíveis; requisitos de banco e migração; notas de compatibilidade.
- Onde: `PATCH_vX.Y.Z[-plN].md` (técnico) e `app/data/changelog.php` (o que o usuário vê, em EN/PT/NL).

**Preservado**
- `alphaN` da série 1.1.0 permanece como está.
- Nomes dos arquivos `PATCH_vX.Y.Z[-plN|-alphaN].md`.
- Exceção `instalada-test` do atualizador.
- Assinatura obrigatória a partir de 1.4.0-pl6.
- Regra histórica do changelog (v1.4.0-pl1).
- Arquivos antigos não são renomeados.

## 10. Processo de trabalho e governança
**Quatro etapas, proporcionais à tarefa**
1. **Proposta** — o que será feito, o problema que resolve e a abordagem.
   Curta, sem ensaio técnico.
2. **Análise** — arquivos, convenções, dependências, riscos e a solução mais
   simples. Tarefa simples: análise breve, sem relatório.
3. **Implementação** — código direto, reaproveitando o que existe, dentro do escopo.
4. **Correção** — testes relevantes, `php -l`, regressões. Repetir a validação
   depois de cada correção. Declarar o que não foi possível validar.

Uma tarefa não está concluída só porque o código foi escrito.

**Autonomia técnica.** Claude Code pode escolher detalhes de implementação,
organizar correções pequenas, corrigir defeitos encontrados dentro da tarefa
autorizada e escolher o método de teste existente. Deve perguntar a Felipe
quando: a regra de produto ou de negócio não está clara; há soluções com
comportamento de produto materialmente diferente; a decisão muda arquitetura
aprovada; uma operação de alto risco exige autorização específica; ou o escopo
não permite prosseguir com segurança. Autonomia técnica não dá autoridade
sobre decisões de produto.

**Papéis (governança aprovada)**
- **Claude Code** — desenvolve, investiga e apresenta evidências. **Não aprova
  o próprio trabalho nem decide o roadmap.**
- **ChatGPT** — revisão técnica independente: riscos, questionamento de
  decisões, recomendação de aprovação ou ajustes. **Não implementa no repositório.**
- **Felipe** — proprietário. Decide prioridades, aprova planos e autoriza
  implementação.

**Fluxo para mudança de código**
1. Plano técnico: arquivos afetados, migrações, testes, versão alvo.
2. Revisão técnica independente (ChatGPT). Revisão favorável **não é autorização**.
3. Decisão final de Felipe.
4. Implementação, só depois da aprovação.
5. Testes, com relato do que rodou e do que foi ignorado; evidências.
6. Nova revisão (ChatGPT) e aprovação final de Felipe.

Exceções (tarefa trivial; tarefa aprovada em bloco) dispensam etapas de
aprovação, nunca as regras de §5 e §12. Um pedido explícito de Felipe com
escopo claro autoriza a implementação; as etapas 2 e 6 (revisão do ChatGPT)
continuam valendo, salvo nas exceções acima.

**Memória automática** pode guardar preferências de trabalho, mas nunca
substitui este arquivo nem as decisões aprovadas.
## 11. Entrega, patches e changelog
- Cada mudança sai como `PATCH_vX.Y.Z[-plN].md` + `manifest.json`
  (`version`, `requires`, `files` com sha256).
  - Série 1.6.x: `PATCH_v1.6.0-plN.md`.
  - A partir de 1.7.0: `PATCH_v1.7.0.md`, `PATCH_v1.7.1.md` etc., sem `-plN`.
  - Pré-lançamentos seguem a nomenclatura da §9 quando houver documentação técnica específica.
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
- Criar tag Git, release, push, merge ou deploy.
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

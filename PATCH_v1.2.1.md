# PATCH fnControl v1.2.1

- **Versão:** 1.2.1
- **Requires:** 1.2.0-pl2
- **Base:** código-fonte integral `fnControl_source_v1.2.0-pl2.zip`
- **Escopo:** Parte A (espaçamento após vírgulas em endereços) e Parte B (permissões de exportação CSV)
- **Migrations:** `016_customer_comma_spacing.sql`, `017_export_permissions.sql`

## 1. Parte A — endereços

### Prevenção

Foi criada uma única função partilhada, `normalize_address_commas(string): string`, em `app/core/helpers.php`.

Ela é aplicada aos campos `street` e `postcode_city`:
- ao criar ou editar um cliente;
- ao importar clientes por CSV;
- no backfill de clientes existentes após a migration 016.

A função insere um espaço após vírgula quando não existe espaço. A única exceção é a vírgula entre dois dígitos, como `10,5`. Não transforma acentos, maiúsculas ou outros caracteres.

### Correção dos registos existentes

A migration `016_customer_comma_spacing.sql` executa `DO 1;`, um no-op compatível com `PDO::exec()`, pois não é necessário DDL.

**Nota da revisão de produção:** o updater executa `run_pending_migrations()` usando o `migrations.php` antigo, já carregado na memória. Por isso, a chamada PHP pós-migration `normalize_existing_customer_addresses()` não foi executada durante a instalação da 1.2.1. A rotina foi executada manualmente após a instalação, corrigindo os 23 clientes identificados. A rotina permanece idempotente quando executada manualmente.

A rotina:
- lê e atualiza exclusivamente `customers.street` e `customers.postcode_city`;
- cria um evento de Histórico por cliente efetivamente alterado, com os valores before/after;
- não cria eventos nem executa UPDATE quando os valores já estão normalizados;
- não consulta nem altera `shipments` ou qualquer outra tabela.

A rotina é idempotente: uma segunda execução não altera registos nem cria eventos adicionais. A correção dos 23 clientes em produção foi feita por execução manual, não pelo updater.

### Revisão dos casos de `data/customers.csv`

A tabela abaixo mostra os 23 casos encontrados no CSV de referência. É uma lista para revisão, não uma atualização do ficheiro CSV dentro do pacote.

| Cliente | Campo | Antes | Depois |
|---|---|---|---|
| adnet S.L. | street | Rossgassmoos 10,RAMPE 5-8 | Rossgassmoos 10, RAMPE 5-8 |\n| ALSO France SAS | street | Actebis Logistique,21 Rue du 21 Eme Siecle | Actebis Logistique, 21 Rue du 21 Eme Siecle |\n| AREC PERIPHERALS, INC | street | 5F., No.22, Songjiang Rd.,jhongshan District | 5F., No.22, Songjiang Rd., jhongshan District |\n| BRACK.CH AG / Competec Logistik | street | Rossgassmoos 10,RAMPE 5-8 | Rossgassmoos 10, RAMPE 5-8 |\n| Costar | street | No.8-1,LN.365,SEC.1 Jhongyang Rd,tucheng Dist. | No.8-1, LN.365, SEC.1 Jhongyang Rd, tucheng Dist. |\n| ELKO Grupa AS | street | D.3,k.4,lit. A, Pom.34n | D.3, k.4, lit. A, Pom.34n |\n| Elmia AB | street | Dreamstore ,webhallen,elmiavagen 11 | Dreamstore , webhallen, elmiavagen 11 |\n| E-tec Electronic GmbH | street | Partizanska 228,UGRINOVIC | Partizanska 228, UGRINOVIC |\n| EWE Comp D.O.O. | street | Cara Dusana 212,ZEMUN | Cara Dusana 212, ZEMUN |\n| Grobill | street | ZAE de L'europe,rue de Bruxelles | ZAE de L'europe, rue de Bruxelles |\n| Gulser Computers | street | Tec ''merey'' Sector A,2, Suyunbai | Tec ''merey'' Sector A, 2, Suyunbai |\n| Hi-Tech | street | Via Umberto L ,213/a | Via Umberto L , 213/a |\n| Main Focus (Hong Kong) Logistics Limited | street | G/f,tins,centre Block Ii,3 Hung Cheung Road | G/f, tins, centre Block Ii, 3 Hung Cheung Road |\n| Micro Components SRL | street | Soseaua de Centura 27−28,HALA C5 | Soseaua de Centura 27−28, HALA C5 |\n| MLC Medien Logistik Center GmbH&Co | street | Z.vfg.computec Pramien-Nr 1120872/73/74,MERKURRING 60-62 | Z.vfg.computec Pramien-Nr 1120872/73/74, MERKURRING 60-62 |\n| SA Sodifa | street | Parc de Montredon,12 Rue D'apollo | Parc de Montredon, 12 Rue D'apollo |\n| SHS Computer SPRL | street | 2A,FREDDY Floor Terwagne | 2A, FREDDY Floor Terwagne |\n| Skin Media SRL | street | 46-48 Ocna Sibiului Str.,sector 1 | 46-48 Ocna Sibiului Str., sector 1 |\n| Systems Projects LTD. | street | Moskovskiy Prospect 2/6,LIT A Office 115 | Moskovskiy Prospect 2/6, LIT A Office 115 |\n| Ticnova Quality Team S.L. Barebone S.L. | street | C/ignasi Iglesias,161 | C/ignasi Iglesias, 161 |\n| Turtle Entertainment GMBH | street | Kolnmesse,messeplatz 1,HALLE 8,STAND B-060 | Kolnmesse, messeplatz 1, HALLE 8, STAND B-060 |\n| Ultra Technics LLC | street | 93 ,kievsky Str. | 93 , kievsky Str. |\n| Varova Oy | street | Logistikka- Alue C2,SEILORINKATU 1C - Door C36 | Logistikka- Alue C2, SEILORINKATU 1C - Door C36 |\n
Casos de controlo:
- `Rd.,jhongshan` → `Rd., jhongshan`
- `Rossgassmoos 10,RAMPE 5-8` → `Rossgassmoos 10, RAMPE 5-8`
- `10,5` → inalterado
- `a, b` → inalterado
- `Kağıthane` e `Épinettes` mantêm os respetivos caracteres acentuados; caracteres não latinos também são preservados.

Os dois registos com palavras coladas (IDs 5 e 60) não são corrigidos por esta função, conforme a especificação. Permanecem para correção manual pelo Felipe.

## 2. Parte B — permissões de exportação CSV

### Novas permissões

Foram adicionadas ao catálogo, às dependências, à matriz de papéis e ao diálogo de permissões individuais:
- `customers.export` (depende de `customers.view`);
- `carriers.export` (depende de `carriers.view`);
- `shipments.export` (depende de `shipments.view`).

Os rótulos foram traduzidos em EN/PT/NL.

### Defaults e migration 017

`permission_default()` devolve `false` para qualquer permissão terminada em `.export` para todos os papéis não-admin, incluindo `operator`, `viewer`, `logistics` e papéis personalizados. Admin mantém acesso total.

A migration `017_export_permissions.sql` usa `INSERT IGNORE ... SELECT` para gravar `allowed=0` para cada um dos três novos privilégios em todos os papéis existentes cujo `key` não seja `admin`. É idempotente e cobre papéis personalizados existentes.

Um override individual `allowed=1` continua a poder conceder a permissão, desde que o utilizador também tenha a permissão `.view` correspondente.

### Servidor e interface

As três rotas `?export=1` agora executam `require_perm('<screen>.export')` no servidor. Os botões de exportação são exibidos apenas quando `can('<screen>.export')` é verdadeiro.

A proteção existente contra injeção de fórmulas CSV foi mantida.

## 3. Arquivos alterados/adicionados

- `app/core/helpers.php`
- `app/core/migrations.php`
- `app/core/auth.php`
- `app/views/customers.php`
- `app/views/carriers.php`
- `app/views/shipments.php`
- `app/views/users.php`
- `app/views/user-dialog.php`
- `lang/en.php`, `lang/pt.php`, `lang/nl.php`
- `sql/migrations/016_customer_comma_spacing.sql`
- `sql/migrations/017_export_permissions.sql`
- `tests/version_sequence_test.php`
- `tests/address_normalization_test.php`
- `tests/export_permissions_test.php`
- `VERSION`, `CHANGELOG.md`, `CHECKSUMS.sha256`, `manifest.json`

## 4. Testado aqui

- SHA-256 do pacote-base conferido contra o valor dos documentos de contexto e especificação.
- `php -l` nos arquivos PHP alterados: sem erros de sintaxe.
- `tests/address_normalization_test.php`: PASS, incluindo os quatro casos obrigatórios, acentos, caracteres não latinos, idempotência da função e uso partilhado em save/import.
- `tests/address_migration_idempotency_test.php`: PASS, confirma um evento por cliente alterado e zero alterações/eventos na segunda execução.
- `tests/export_permission_override_test.php`: PASS, confirma override individual `allowed=1`.
- `tests/export_permissions_test.php`: PASS para catálogo, defaults Admin-only, dependências, proteção das três rotas/botões e conteúdo idempotente da migration 017.
- `tests/version_sequence_test.php`: PASS, incluindo `1.2.1 > 1.2.0-pl2`.
- Suíte PHP: 39 de 40 testes passaram; o único bloqueio é a ausência de `mbstring` neste ambiente para concluir `pl120_2_refs_uppercase_test.php`.
- `tests/pl120_1_customer_id_test.php`: PASS.
- `tests/pl120_2_refs_uppercase_test.php`: as duas verificações estáticas passaram, mas o teste completo não pôde terminar neste ambiente porque a extensão PHP `mbstring` não está instalada (`mb_strtoupper()` indisponível).
- Estrutura do ZIP, declaração de todos os arquivos no manifest e SHA-256 individual dos arquivos gerados: verificados após empacotamento.

## 5. Pendente em produção

- Aplicar o pacote numa cópia da instalação usando o updater real e confirmar as migrations 016 e 017 no MariaDB 11.8.
- Confirmar a contagem de clientes alterados e os eventos before/after no Histórico. O diagnóstico de produção indicou 23 clientes com vírgula sem espaço; os valores reais de produção não foram exportados nem incluídos neste pacote.
- Validar com contas reais Operator, Viewer e Logistics que recebem 403 e não veem os botões; validar Admin e um override individual `allowed=1`.
- Executar as views em Chromium e confirmar zero erros de console e zero violações CSP.
- Validar os layouts em 1280, 768 e 390 px, sem rolagem horizontal.
- Executar a suíte completa no ambiente de revisão com PHP 8.5 e `mbstring` (o teste acima ficou bloqueado pela extensão ausente) e concluir a validação no navegador antes da instalação em produção.

## 6. Limites respeitados

Não foram adicionadas tabelas de lote, tela de Address Cleanup, mecanismo de undo, dependências externas ou alterações na infraestrutura. `config.php`, `storage/`, `install.lock` e `public/install/` não fazem parte do pacote.

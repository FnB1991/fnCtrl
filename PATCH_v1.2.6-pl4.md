# fnControl — PATCH v1.2.6-pl4

**Requer:** 1.2.6-pl3  
**Versão:** 1.2.6-pl4  
**Tipo:** incremental, sem migração de banco de dados.

## Escopo implementado

### 1. Menu de ações dos Envios sem flash
- O painel do menu começa com `visibility:hidden`.
- Ao abrir, o JavaScript move o painel para `document.body`, calcula e aplica `left`/`top`, e somente então adiciona `is-positioned`.
- Ao fechar, remove `is-positioned` antes de devolver o painel ao `<details>`.
- O clique no `<summary>` usa `preventDefault()` e controla a abertura depois do posicionamento.
- Mantidos fechamento por clique fora, Escape, resize e saída do mouse após 400 ms; foco e navegação por setas permanecem.

### 2. Clientes: retorno à linha
- Cada linha da tabela recebe `id="customer-{id}"`.
- Os formulários existentes continuam enviando `return_q`, `return_active` e `return_page`; os redirects mantêm o filtro e a página e acrescentam a âncora do cliente.
- O script existente `return-highlight.js` centraliza a linha e aplica o destaque temporário de aproximadamente dois segundos.
- Isso cobre edição e os resultados do fluxo Verificar, inclusive sem resultado, indisponibilidade e revisão aceita/recusada.

### 3. OSM: “sem resultado” não é falha técnica
- Resposta HTTP 200 com JSON válido, mesmo que a lista esteja vazia, representa serviço disponível e resultado normal.
- O usuário recebe `customer_verify_no_result`; não é criado evento `Customer verification failed`.
- Falhas de transporte, HTTP ou JSON inválido continuam registradas sem expor corpo da resposta.
- `available` agora representa disponibilidade da consulta; `verified` representa uma verificação efetiva. A tela de Clientes só grava os campos de verificação quando `verified=true`.
- O Novo CMR mostra a mensagem específica retornada pelo serviço, em vez de substituir um “não encontrado” por “serviço indisponível”.

### 4. Menu Mais no celular
- Links de navegação, Trocar senha e Sair usam ícones de 20 px e alinhamento à esquerda.
- Itens com altura uniforme de 48 px e separadores entre grupos.
- Idioma usa três botões segmentados de 44 × 36 px: EN, PT e NL; sem separadores de texto; `aria-current="true"` no idioma ativo.
- Sair permanece em vermelho. O seletor de idioma do topo desktop não foi alterado.

### 5. Novo CMR: VAT e Responsável
- VAT opcional movido para `01 · Destinatário`, imediatamente após País.
- Rótulos atualizados em EN/PT/NL.
- `04 · Responsável` deixa de ser um card dentro do card e deixa de repetir o rótulo; o select usa “Usuário responsável”.
- Ao corrigir um CMR, `vat_number` só é atualizado se `customer_vat_number` estiver presente no POST. Sem o campo, o valor atual é preservado.

### 6. Idioma após expiração de sessão
- `current_lang()` ignora `lang` da URL quando `expired=1`.
- O parâmetro residual do redirecionamento de sessão expirada não grava idioma na sessão nem no cadastro do usuário.
- Depois do login, `totp_complete_login()` continua usando o idioma salvo em `users.language` quando não houve seleção explícita na sessão.

## Arquivos alterados
- `VERSION`, `CHANGELOG.md`, `app/data/changelog.php`
- `app/core/customer_verification.php`, `app/core/helpers.php`, `app/core/render.php`, `app/core/shipments.php`
- `app/views/customers.php`, `app/views/new.php`
- `lang/en.php`, `lang/pt.php`, `lang/nl.php`
- `public/assets/app.css`, `public/assets/shipments.js`
- testes PHP e Chromium listados no pacote.

## Migração e compatibilidade
- `migrations: []`.
- Não altera schema ou dados do banco.
- Não altera geração, layout ou conteúdo do PDF do CMR.
- Não altera snapshots dos envios.
- Não inclui `config.php`, `storage/`, arquivos de instalação ou credenciais.
- Mantém CSP sem scripts inline e sem atributos `on*`; JavaScript permanece em arquivo externo.
- CSS novo foi acrescentado ao final de `public/assets/app.css`.

## Testes executados
- PHP lint: 114 arquivos sem erros.
- Testes PHP: 60/60 arquivos passaram.
- Sintaxe JavaScript: 9/9 arquivos passaram em `node --check`.
- CSP: sem handlers inline ou `javascript:` nos arquivos cobertos pelo teste.
- Chromium direcionado: menu Envios quadro a quadro, seletor Mais mobile EN/PT/NL a 390 px, auditoria de contraste EN/PT/NL a 1280/390 px, contraste de tema e botões Clientes/Transportadoras em EN/PT/NL a 1280 px.
- Testes de OSM: resposta válida sem resultados não cria evento de falha; JSON inválido continua sendo falha técnica.

Não foram feitas consultas reais ao OSM/VIES nem alterações em banco de produção durante a validação local.

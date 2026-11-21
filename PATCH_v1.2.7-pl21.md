# fnControl v1.2.7-pl21 — Novidades por versão + confirmações da página do envio

- **Version:** `1.2.7-pl21` · **Requires:** `1.2.7-pl20` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## 1. Bug: "Mark loaded" pela página do envio (relatado pelo usuário)
- Envios → abrir o envio → **Mark loaded**: a confirmação mostrava `Confirm marking SH {sh} for {customer} as loaded? Pallets: {pallets}.` (os nomes dos campos sem os dados). O mesmo acontecia na confirmação de **Cancelar**.
- Causa: `app/views/detail.php` passava os valores sem nome (`[$sh, …]`) para `t()`, que só substitui `{nome}`.
- Correção: `['sh'=>…, 'customer'=>…, 'pallets'=>…]` nas duas confirmações.
- Novo teste `v127pl21_translation_placeholders_test.php`: analisa (tokenizer do PHP) todas as chamadas `t('chave', [...])` de `app/` e `public/` e falha se algum `{placeholder}` do texto EN/PT/NL não for passado com nome. Varreu 62 chamadas; só estas duas tinham o problema.

## 2. Carregamento: atualização automática
- A cada 60 s a lista era remontada pelo JavaScript com outra estrutura (sem os wrappers `loading-customer` / `loading-carrier-actions`), e a coluna Transportadora ficava "To be definedLoad". `refreshLoadingTable()` agora gera exatamente o mesmo HTML do servidor (conferido em produção: HTML idêntico).

## 3. Novidades
- A página parou na 1.2.6-pl4. Reescrita: **uma entrada por versão**, com as PLs incluídas (1.2.7 = pl1–pl21; 1.2.6 = pl1–pl6).
- Só mudanças que o usuário do dia a dia percebe. Saíram: telas/funções só de admin (revisão de clientes, junção, atualizações, banco de dados, usuários/contas protegidas, Ajustes de página, permissões), histórico técnico e correções internas. 11 versões, 37 itens, EN/PT/NL.
- Selo **Instalado** calculado pelo `VERSION` (antes fixo na 1.2.6-pl1). Data = a mais recente PL **aplicada** daquela versão no histórico do atualizador.
- Novo teste `v127pl21_changelog_test.php` (11 verificações; renderiza a página com histórico simulado). `v126_page_setup_changelog_test.php` atualizado para o novo contrato.

## Testes
- Suíte: 88/88.

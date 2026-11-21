# fnControl v1.2.7-pl2 — Correção do layout de Clientes

- **Version:** 1.2.7-pl2 · **Requires:** 1.2.7-pl1 · **Migration:** nenhuma · **Tipo:** só CSS

## Problema
A 1.2.7 acrescentou a coluna "Endereço verificado" na tabela de Clientes (8 colunas), mas as larguras continuaram as da versão antiga, de 7 colunas. A coluna de ações ficou com 0 px, e os botões Editar/Desativar saíam para fora da tabela (Desativar ficava cortado).

## Correção
Larguras novas para 8 colunas (admin/editor) e 7 colunas (sem ações), somando 100%, dentro do `@media(min-width:900px)` e no final do `app.css`. O cabeçalho "Endereço verificado" não quebra mais no meio da palavra.

Conferido em produção, com o CSS injetado no navegador: 0 botões fora da célula nas 25 linhas.

## Arquivos
`VERSION`, `public/assets/app.css`, `tests/v127pl2_customers_columns_test.php`, `tests/v125_customer_and_layout_test.php` (atualizado para 8 colunas), `PATCH_v1.2.7-pl2.md`.

## Testes
69/69.

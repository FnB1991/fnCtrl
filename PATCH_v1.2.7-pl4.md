# fnControl v1.2.7-pl4 — Padrão de alinhamento em todas as listas

- **Version:** 1.2.7-pl4 · **Requires:** 1.2.7-pl3 · **Migration:** nenhuma · **Tipo:** só CSS

## Padrão
- **Títulos e conteúdo sempre alinhados à esquerda** em todas as tabelas: Clientes, Transportadoras, Envios, Carregamento, Usuários, Histórico, Painel, Atualizações, Banco de dados e Integridade.
- **Ações começam à esquerda da coluna**, embaixo do título "Ações". A centralização da pl3 foi desfeita.
- **Envios:** o "⋯" fica sempre na mesma posição, com ou sem o botão Corrigir.
- **Transportadoras:** barra de botões compacta e busca larga, igual a Clientes.

## Arquivos
`VERSION`, `public/assets/app.css` (o bloco centralizado da pl3 e o `text-align:center` da coluna Verificado da pl2 foram removidos), `tests/v127pl4_table_alignment_test.php`, `tests/v127pl3_customers_toolbar_test.php` e `tests/v127pl2_customers_columns_test.php` (atualizados), `PATCH_v1.2.7-pl4.md`.

## Testes
71/71. Conferido em produção, com o CSS injetado no navegador, em Clientes.

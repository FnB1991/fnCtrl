# fnControl v1.2.7-pl3 — Layout da página Clientes

- **Version:** 1.2.7-pl3 · **Requires:** 1.2.7-pl2 · **Migration:** nenhuma · **Tipo:** só CSS

## Mudanças
- **Topo:** "Adicionar cliente", "Importar/exportar CSV" e "Exportar CSV" ficam lado a lado numa barra só (antes eram três faixas empilhadas). Quando um painel é aberto, ele ocupa a largura toda, como antes.
- **Filtros:** a busca ocupa o espaço livre e o Status tem largura fixa de 200 px, com o botão Pesquisar ao lado, tudo alinhado pela base.
- **Ações:** o cabeçalho "Ações" e os botões Editar/Desativar ficam centralizados na coluna (só no desktop).
- O escopo é só a página Clientes (`main:has(> .customer-filters)`). O celular não muda.

Conferido em produção com o CSS injetado no navegador, com o painel "Adicionar cliente" aberto e fechado.

## Arquivos
`VERSION`, `public/assets/app.css`, `tests/v127pl3_customers_toolbar_test.php`, `PATCH_v1.2.7-pl3.md`.

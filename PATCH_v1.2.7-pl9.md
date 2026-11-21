# fnControl v1.2.7-pl9 — Hotfix da página de revisão

- **Version:** `1.2.7-pl9` · **Requires:** `1.2.7-pl8` · **Migration:** nenhuma

## Correção
- `index.php` carrega `app/views/<rota>.php`, mas a pl7 criou `app/views/customer-review.php` para a rota `customers-review`. Resultado: "Página não encontrada" na Revisão de clientes, e também em aplicar/recusar sugestões, junção e Desfazer do Histórico (todos enviam POST para essa rota).
- Arquivo renomeado para `app/views/customers-review.php`; o antigo é removido (`delete` no manifest).
- Padrão de `customer_bulk_verify` unificado em `'1'` (igual à migração 021 e à tela de Configurações). A pl8 usava `'0'` no código e `'1'` na tela.

## Testes
- Novo `tests/v127pl9_route_view_files_test.php`: toda rota do menu precisa ter o arquivo de view correspondente; o arquivo antigo não pode existir.
- Testes da pl7/pl8 atualizados para o novo nome. Suíte: 77/77.

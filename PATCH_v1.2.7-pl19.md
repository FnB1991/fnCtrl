# fnControl v1.2.7-pl19 — Números duplicados e itens antigos na fila (inclui a pl18)

- **Version:** `1.2.7-pl19` · **Requires:** `1.2.7-pl17` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. A pl18 não foi instalada; este patch contém a pl18 + o ajuste da revisão dela.

## Encontrado na fila de produção depois da pl17 (403 itens)
1. **Número duplicado**: "Stafford Park 6" → "Stafford Park 6 6" (o OSM devolve `road="Stafford Park 6"` e `house_number="6"`); "117 Quai de Valmy" → "117 117;119 Quai de Valmy" (o OSM devolve uma lista "117;119").
2. **Itens de rodadas antigas não eram fechados**: 19 clientes tinham o item antigo (rodada da pl13, sem a regra de cidade — ex.: "London → Greater London", "Højbjerg → Aarhus", aplicáveis) e o item novo (ex.: "Cidade diferente"). A verificação nova não tocava nos itens abertos anteriores.

## Correções
`app/core/customer_verification.php`
- `house_number` com lista (`;`/`,`): usa o número digitado se estiver na lista, senão o primeiro.
- Número que já faz parte do nome da rua no OSM não é acrescentado de novo.
- Proteção geral: um número digitado nunca aparece mais vezes na sugestão do que na rua digitada.

`app/core/customer_quality.php`
- `customer_review_hash()` (mesmo cálculo de antes, agora reutilizável).
- `customer_review_supersede()`: ao gravar o resultado de uma verificação em massa, os itens ABERTOS de verificação (`address_suggestion`, `address_not_found`, `postcode_mismatch`, `city_mismatch`) do mesmo cliente com outro resultado passam a `auto_closed`. Cliente verificado sem diferenças → todos os itens abertos de verificação dele passam a `auto_closed`. Duplicidades/junção e itens já aceitos/recusados não são tocados.
- `customer_review_enqueue()`: se o mesmo resultado já existe como `auto_closed`, ele é reaberto (antes a chave única bloqueava). Itens recusados continuam recusados.

## Ajuste da revisão da pl18 (pl19)
- Reabertura de um item `auto_closed` com o mesmo resultado agora atualiza `current_value`, `suggested_value`, `other_customer_id` e `created_at` (além de status/resolved_*). O operador sempre vê os dados atuais do cliente, mesmo que o endereço tenha mudado entre o fechamento e a reabertura.
- `created_at` usa `CURRENT_TIMESTAMP`, igual ao valor padrão da coluna na migração 021.

## Pacote completo
- O `manifest.json` antigo (1.0.11) que aparecia na raiz do zip de código completo era um resto do ambiente de testes e foi removido desse zip. Não faz parte da aplicação nem do patch.
- `VERSION.chk` (1.0.14) é um arquivo antigo que já existe na produção; nenhum código o usa. Mantido para o zip refletir a produção.

## Testes
- Novo `tests/v127pl18_numbers_supersede_test.php` (15 verificações; integrado com SQLite para a fila). No código da pl17 falham 8; as 3 novas da pl19 (endereço alterado entre fechamento e reabertura) falham 2 no código da pl18.
- Suíte: 85/85. Requer `pdo_sqlite` (já confirmado no servidor).

## Depois de instalar
- Rodar "Verificar todos agora": todos os clientes da fila estão sem data de verificação e serão reprocessados; os itens antigos são fechados automaticamente.

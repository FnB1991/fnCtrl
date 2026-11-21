# fnControl v1.2.7-pl17 — Ciclo de vida do verified_at (inclui pl14, pl15 e pl16)

- **Version:** `1.2.7-pl17` · **Requires:** `1.2.7-pl13` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. pl14, pl15 e pl16 não foram instaladas; este patch contém as três + o ajuste da revisão da pl16.

## pl14 + pl15 (resumo)
- Placeholders `{postcode}`/`{source}` nas traduções de CEP.
- Regra de cidade: mesmo CEP + cidade fora dos níveis OSM → ≥ 80% sugestão normal (erro de digitação); < 80% cidade mantida + `city_found` + item `city_mismatch` (não aplicável). Similaridade nunca esconde divergência.
- `customer_verify_online()` devolve `verified_at=null` quando há `postcode_found`/`city_found`.

## Correções da revisão da pl15 (pl16) — `app/core/customer_quality.php`
- **P0.1** `address_suggestion`: `_verified_at = $v['verified_at'] ?? null` (antes `?? gmdate()` criava uma data artificial).
- **P0.2** Nova `customer_verification_clear_unresolved()`: quando a verificação em massa encontra `postcode_found`/`city_found` (sozinhos ou junto com outra diferença), limpa o `verified_at` anterior do cliente (`verified_source` é mantido) e registra `Customer verification cleared` (`source=auto`) no Histórico.
- **P0.3** `customer_review_apply_item()`:
  - `_verified_at` é lido com `array_key_exists` → `null` é gravado como `NULL` (antes `isset()` ignorava e a data antiga ficava);
  - com `postcode_found`/`city_found` na sugestão: `postcode_city` não é aplicado (a divergência sinalizada não se resolve indiretamente), `verified_at` fica `NULL`, `verified_source` não é alterado;
  - `identity_key` calculada só com os campos realmente aplicados.
- Sem flags: comportamento anterior (sugestão aplicada com data e origem reais).

Não alterados: regra dos 80%, OSM/VIES, retry/throttle/pausa, traduções.

## Ajuste da revisão da pl16 (pl17)
- `customer_review_apply_item()`: com `postcode_found`/`city_found` na sugestão, `verified_at` é sempre gravado como `NULL`, mesmo se a sugestão não tiver `_verified_at` (a garantia não depende mais do formato do item).
- Teste: 16ª verificação no teste integrado (sugestão com `city_found` sem `_verified_at` em cliente com data antiga). No código da pl16 essa verificação falha.

## Testes
- Novo `tests/v127pl16_verified_at_integration_test.php` — **integrado**: SQLite em memória, executa o `customer_bulk_verify_batch()` e o `customer_review_apply_item()` reais (só a sintaxe específica do MariaDB é traduzida: INSERT IGNORE, FOR UPDATE, DATE_SUB, information_schema). 16 verificações, cobrindo os 9 cenários pedidos + recusa de tipos não aplicáveis + sugestão limpa. No código da pl15 falham 6.
- Correção de contagem: `v127pl15_city_rule_test.php` tem **23** verificações (a nota da pl15 dizia 27 por engano).
- Suíte: 84/84. O teste integrado precisa de `pdo_sqlite`; os de verificação precisam de `mbstring`. `v127pl13_vies_units_test.php` (~23 s) e o novo teste (~20 s) respeitam o intervalo real do Nominatim; use timeout ≥ 60 s.

## Depois de instalar
- Recusar o item antigo "Hüllhorst → Schnathorst" (cliente 636).
- Rodar "Verificar todos agora": clientes com divergência de cidade/CEP ficam sem data de verificação e aparecem na fila.

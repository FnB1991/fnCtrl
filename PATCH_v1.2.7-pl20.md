# fnControl v1.2.7-pl20 — Casos reais da fila depois da pl19

- **Version:** `1.2.7-pl20` · **Requires:** `1.2.7-pl19` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT.

## Encontrado na fila de produção (pl19, 384 itens, 77 sugestões analisadas)
1. **CEP mantido + cidade de outro lugar**: quando o OSM achava outro CEP, o CEP digitado era mantido, mas a cidade era trocada pela do outro lugar. Ex.: "N12 8BU - London" → "N12 8BU - Greater London" (OSM achou outra Percy Road, CR4 4JU); "Bromma" → "Stockholm" (OSM 168 65); "Saint-Ouen" → "Saint-Ouen-sur-Seine" (OSM 93400). A aplicação já não trocava a cidade (pl16), mas a tela mostrava uma sugestão que não aconteceria.
2. **Outro alfabeto**: Sérvia — "Cara Dusana 212" → "Цара Душана 212" (RS não estava no mapa de idiomas; o OSM devolve o nome local em cirílico).
3. **Letra do número**: "28 B Rue de l'Abbaye" → "28 Rue de l'Abbaye" (perdia o B); "Lilla Brogatan 3" → "3B" (acrescentava).

## Correções (`app/core/customer_verification.php`)
1. CEP digitado válido e OSM com outro CEP → a cidade digitada também é mantida; a cidade do OSM vai para `notes['city_found']` (com `city_source` igual à origem do CEP). Sem outras diferenças, o item da fila é `postcode_mismatch` com os dois avisos.
2. Registro digitado só em alfabeto latino nunca recebe rua/cidade em outro alfabeto (`\p{Latin}`/`\p{Common}`). `RS`/`ME` → `sr-Latn`, `BA` → `bs,hr,sr-Latn` no `accept-language`.
3. Letra do número da casa nunca é acrescentada, removida ou trocada (comparação sem diferenciar maiúsculas: "12A" = "12a"). Palavra da rua após o número ("5 Chanturia") não é confundida com letra.

## Testes
- Novo `tests/v127pl20_queue_findings_test.php` (12 verificações com os casos reais). No código da pl19 falham 8.
- `v127pl14_review_fixes_test.php` agora carrega também `customer_quality.php` (formatos reais de CEP, como o bootstrap da aplicação faz). Sem isso, "5611" era aceito como CEP NL válido só no teste.
- Suíte: 86/86.

## Depois de instalar
- Rodar "Verificar todos agora". Os itens são recalculados e os antigos fechados (pl18/pl19).

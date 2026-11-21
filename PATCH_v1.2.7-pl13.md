# fnControl v1.2.7-pl13 — Verificação de endereços segura (inclui pl11 + pl12)

- **Version:** `1.2.7-pl13` · **Requires:** `1.2.7-pl10` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. pl11 e pl12 não foram instaladas; este patch contém as duas + as correções da 2ª revisão.

## pl11 + pl12 (resumo)
- Nominatim em idioma local; retry só com a parte numerada; retry com 403/429/transporte/JSON inválido = indisponível.
- Número da rua nunca some; cidade digitada mantida se aparecer em qualquer nível OSM; CEP válido nunca trocado (qualquer origem).
- `postcode_found`/`postcode_source` no item da fila; tipos não aplicáveis bloqueados na tela e no backend; tipos traduzidos; "selecionar todos" com estado indeterminado.

## Correções da 2ª revisão (pl13)
**P0.1 — falha do OSM isolada do VIES**
- `$osmAttempted`/`$osmAnswered`: se o OSM foi consultado e não respondeu (pausa, 403/429, transporte, JSON inválido, retry falho), o resultado é sempre `available=false`, `verified=false`, independentemente da resposta do VIES (válido ou `isValid=false`). Corrige também o caso pré-existente "1ª consulta 429 + VIES inválido".
- Validação só pelo VIES continua quando não há endereço para consultar no OSM.

**P0.2 — endereço VIES incompleto**
- O endereço bruto do VIES é guardado (`$viesRaw`). Rua/CEP do VIES só são aceitos se o próprio VIES trouxe um CEP igual ao digitado (mesmo lugar) ou se o CEP digitado está vazio/inválido. Sem CEP no VIES → endereço de entrega mantido inteiro.
- A proteção do VIES roda antes da proteção de número, para que a reversão também passe por ela.

**P1 — unidades, prédios, números com barra**
- Rua com vírgula: só o segmento da rua é corrigido; os outros ("Het Rondeel", "Apt 3", "Unit 4", "Gebouw B", "Bus 2"…) são mantidos. Também quando o OSM acha na 1ª consulta.
- Se, depois de recompor, algum número digitado ainda faltar → rua digitada mantida.
- `customer_split_street_number` reconhece números com barra (`4/55`). Usada só na verificação.

## Testes
- Novo `tests/v127pl13_vies_units_test.php` (23 verificações; no código da pl12 falham 15).
- `v127pl11_osm_guard_test.php`: o caso Saryan passa a esperar "Saryan Street 4/55" (número mantido, nome da rua completado pelo OSM).
- Suíte: 81/81.

## Depois de instalar
Apagar os itens ABERTOS `address_suggestion`/`address_not_found` gerados pela lógica antiga (não toca em clientes) e rodar "Verificar todos agora".

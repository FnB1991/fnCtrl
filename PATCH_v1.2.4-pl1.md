# fnControl v1.2.4-pl1 — Mobile table layout hotfix

**Requires:** fnControl 1.2.4  
**Version:** 1.2.4-pl1  
**Type:** Incremental patch  
**Database migration:** None

## 1. Correção crítica: tabelas no mobile

As regras de layout fixo e larguras percentuais das tabelas Shipments, Loading e Users foram concentradas em `@media (min-width: 900px)`. No mobile, o layout de cards continua ativo. Para garantir que as células não herdem larguras percentuais de desktop, `#loading-table td` e `.shipments-table td` recebem `width:100%!important` no breakpoint de até 899 px; a tabela de Loading também volta a `table-layout:auto`.

As larguras de desktop somam 100% em cada tabela:

- Shipments: 12 + 22 + 18 + 11 + 9 + 12 + 16 = 100%.
- Loading: 12 + 22 + 18 + 9 + 11 + 28 = 100%.
- Users: 17 + 18 + 13 + 11 + 9 + 14 + 18 = 100%.

## 2. Células da lista de Envios

O conteúdo das células passou a ficar dentro de um único elemento filho, separado do rótulo `:before` gerado pelo grid mobile:

- Referências: `div.shipment-ref-list`, com cada referência em seu próprio `span` de bloco.
- Pal · Qtd: `div.shipment-qty-inline`.
- Data: `div.shipment-date-stack`.

Isso impede que nós de texto ou elementos irmãos sejam tratados como itens de grid independentes e caiam na coluna do rótulo.

## 3. Testes de regressão

O fixture de renderização foi atualizado para apresentar duas referências reais nas linhas de Loading e Envios. O novo teste Chromium `tests/v124pl1_mobile_browser_test.py` carrega as views PHP renderizadas e valida a 390 px:

- Existe uma linha de dados não vazia em Loading e em Envios.
- A linha de Envios contém duas ou mais referências individuais.
- A linha de Loading contém duas ou mais referências.
- Nenhuma célula de dados tem largura inferior a 150 px.
- Os três wrappers de conteúdo das células de Envios são elementos filhos únicos.
- Não há overflow horizontal da página.

Resultados executados:

- **PHP regression suite:** 46/46 testes passaram.
- **PHP view rendering:** 7/7 views passaram.
- **Chromium desktop smoke:** a tabela manteve `table-layout:fixed` e o menu de ações abriu e ficou clicável nas resoluções 1280, 1366 e 1920 px.
- **Chromium mobile:** Loading e Envios passaram com linhas reais a 390 px, referências múltiplas e células com pelo menos 150 px.
- **CSP:** teste estático passou; nenhuma alteração introduz scripts inline ou atributos `on*=`.
- **PHP lint:** todos os arquivos PHP alterados passaram.

Os testes foram executados em ambiente local com fixtures; o banco de produção não foi conectado.

## 4. Arquivos incluídos

- `public/assets/app.css`
- `app/views/shipments.php`
- `tests/pl2_visual_test.php`
- `tests/pl6_view_render_test.php`
- `tests/version_sequence_test.php`
- `tests/v124pl1_mobile_browser_test.py` (novo)
- `VERSION`
- `CHANGELOG.md`
- `PATCH_v1.2.4-pl1.md`
- `CHECKSUMS.sha256`
- `manifest.json`

O pacote contém somente os arquivos acima. `manifest.json` declara todos os demais arquivos do ZIP e seus SHA-256. O próprio manifest não pode conter um hash de si mesmo.

## 5. Instalação e rollback

Instalar pelo updater de fnControl 1.2.4. Não há SQL nem migração nesta versão. Recomenda-se backup antes da atualização e manter o pacote 1.2.4 disponível para rollback.

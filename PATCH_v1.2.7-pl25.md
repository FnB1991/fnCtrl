# fnControl v1.2.7-pl25 — Acabamento: calibração por dois pontos, textos e visual

- **Version:** `1.2.7-pl25` · **Requires:** `1.2.7-pl24` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. Última PL da 1.2.7.

## 1. Calibração do CMR por dois pontos (Ajustes de página → CMR)
- A folha de calibração agora é impressa **com a configuração atual** e tem duas cruzes: A (20 mm, 30 mm) e B (180 mm, 270 mm), mais uma linha de controle de 100 mm.
- O admin mede com régua onde as cruzes saíram (distância da borda esquerda e de cima do papel) e digita 4 números. `cmr_calibration_solve()` modela a impressora por eixo (q → q·k + d) e calcula escala X/Y e deslocamento X/Y que cancelam o erro. Aceita vírgula decimal.
- Limites: escala dentro de ±10% e deslocamento até 20 mm, senão recusa com explicação; se a escala ficar mais de 3% longe de 100%, salva mas avisa que provavelmente foi impresso com "Ajustar à página".
- Grava no histórico "CMR calibration applied" com valores antigos e novos.
- `cmr_print_transform()` / `cmr_apply_transform()`: uma fonte só para a transformação, usada pelo PDF do CMR, pela folha de calibração e pela tela.
- **Correção junto:** quando `cmr_scale_y` nunca tinha sido salva, a tela mostrava 1,00, mas a impressão usava 1,02. A tela agora mostra o valor real (1,02).

## 2. Textos traduzidos
- Novo CMR: "Label preview", aba "Label", "Waiting for SH", "Customer name", "Generated on save", "Live preview" e "SH manual required" (no JS, via `data-*`). Título da página: "Novo CMR" (antes "Criar envio"); correção: "Corrigir envio {sh}".
- Prévias de impressão: títulos, instrução da etiqueta Zebra e a página "Documentos prontos".
- PT/NL: "PRÉVIA DA ETIQUETA" → "Prévia da etiqueta"; "SH · SH manual necessário" → "SH manual necessário".
- Status "auto_closed" da revisão de clientes traduzido.

## 3. Clientes e revisão
- Botão "Revisão de clientes" no topo da página Clientes (para quem tem `customers.review`), com o número de itens em aberto.
- Ícone próprio para a revisão (prancheta com check), em vez do ícone do histórico.

## 4. Visual
- Tokens de espaçamento (`--space-1` a `--space-6`), botões com altura 36 px no desktop e 44 px em telas menores, raio 8 px, `.actions` com espaçamento uniforme.
- Tablet (600–899 px): Painel com 2 colunas nos indicadores e rankings.
- Não mudei a base para `rem` nesta PL: trocaria o tamanho de todas as telas de uma vez e precisa ser conferida tela a tela no navegador. Fica para a 1.3.0.

## Correções da revisão do ChatGPT (1ª rodada)
1. **Medidas fora do A4:** X agora é validado entre 0 e 210 mm e Y entre 0 e 297 mm (na tela e dentro de `cmr_calibration_solve()`). Ex.: A X = 40 e B X = 215 é recusado.
2. **Aviso de escala:** limite de 3% nos dois eixos (antes Y usava 5%).
3. **Prévia do CMR na tela sem a transformação:** mantido de propósito e documentado no código. A transformação existe só para cancelar o erro da impressora: o PDF sai em T(p), a impressora leva para P(T(p)) ≈ p. A prévia mostra os dados sobre a imagem do formulário em branco, ou seja, onde eles vão cair **no papel** (p). Aplicar T na tela faria a prévia ficar desalinhada da imagem do formulário justamente depois de calibrar. Quem quiser ver exatamente o PDF usa a prévia de impressão, que mostra o PDF real.

## Testes
- Novos: `v127pl25_calibration_test.php` (4 impressoras simuladas, todos os pontos do CMR a menos de 0,05 mm depois da calibração; medidas absurdas recusadas) e `v127pl25_visual_texts_test.php`.
- Ajustados para o novo contrato (textos traduzidos em vez de inglês fixo): `alpha6_static_test.php`, `final_visual_test.php`.
- Suíte: 94/94.

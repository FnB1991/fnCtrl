# fnControl v1.2.7-pl24 — Correção: dica de campos obrigatórios quebrava o layout do Novo CMR

- **Version:** `1.2.7-pl24` · **Requires:** `1.2.7-pl23` · **Migration:** nenhuma
- Autor: Claude. Revisão: ChatGPT. Encontrado em produção logo após a pl23.

## Problema
- A pl23 inseria a dica "Campos com * são obrigatórios." como primeiro filho do `<form>`. No Novo CMR o formulário é uma grade de 2 colunas (campos | prévia da etiqueta): a dica ocupou a 1ª célula, o cartão do formulário foi para a 2ª coluna e a prévia caiu para baixo.

## Correção
- `hintHost()` (public/assets/app.js): se o formulário for grid/flex, desce até o primeiro contêiner de bloco que tem os campos obrigatórios (no Novo CMR, o `div.card`) e põe a dica ali, depois do título (h1–h3) se houver. Se não achar um contêiner de bloco, não mostra a dica (as marcas * continuam).
- Conferido no navegador em produção (injeção só no navegador, sem alterar o servidor): formulário e prévia voltam lado a lado; a dica fica abaixo de "01 · Destinatário".

## Testes
- `v127pl24_required_hint_layout_test.php`.

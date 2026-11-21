# PATCH v1.0.2 — fnControl Novo envio + marca

**Versão:** v1.0.1 → v1.0.2

## Arquivos incluídos

- `VERSION` — atualiza a versão do sistema para 1.0.2.
- `app/views/new.php` — reorganiza referências dinâmicas, prévia de SH/etiqueta, botões de geração e textos traduzidos.
- `app/core/shipments.php` — traduz mensagens de validação e erro de salvamento usando o idioma ativo; mantém a validação PO apenas para referências Amazon preenchidas.
- `app/core/render.php` — aplica fnControl no título, menu lateral, ícones e rodapé com versão.
- `app/core/settings.php` — não aplicável; configurações de marca ficam na view `app/views/settings.php`.
- `app/views/settings.php` — permite editar nome do produto e gerir separadamente logo do sistema e logo da etiqueta, com remoção e validação de upload.
- `app/core/documents.php` — remove o logo fixo da empresa como fallback da etiqueta; sem logo, imprime nome e endereço à esquerda.
- `public/assets/app.js` — corrige `required` do PO para exigir apenas nas linhas Amazon com referência preenchida.
- `public/assets/app.css` — estilos das linhas dinâmicas e elementos de marca fnControl.
- `public/assets/img/fncontrol-icon.svg` — novo ícone fnControl.
- `public/assets/img/favicon.svg` — favicon fnControl.
- `public/assets/img/apple-touch-icon.png` — ícone Apple de 180 × 180 px.
- `public/image.php` — rota restrita a imagens dentro de `storage/uploads`, com validação de MIME.
- `public/login.php` — marca dinâmica fnControl, logo do sistema e favicon.
- `public/install/index.php` — identidade fnControl no instalador e favicon.
- `public/index.php` — atualiza o nome exibido na página de erro.
- `lang/en.php` — traduções EN para a tela Novo envio, marca e erros de validação.
- `lang/pt.php` — traduções PT para a tela Novo envio, marca e erros de validação.
- `lang/nl.php` — traduções NL para a tela Novo envio, marca e erros de validação.

## Arquivos a APAGAR no servidor

- `public/assets/<logo-da-empresa>.jpg` (logo fixo antigo, removido)
- `public/assets/<logo-da-empresa>.png` (logo fixo antigo, removido)

Apague esses dois arquivos manualmente após aplicar o patch. Eles não são incluídos no ZIP.

## Atualizar banco

**Não.** Nenhuma alteração de schema ou migração é necessária. O nome `app_name` e os caminhos dos logos são gravados na tabela `settings` já existente.

## Como aplicar

1. Faça backup dos arquivos listados acima que já existirem no servidor.
2. Extraia `CMR_patch_v1.0.2.zip` diretamente sobre a raiz do site, preservando os caminhos e substituindo os arquivos.
3. Apague os dois logos antigos indicados acima e atualize a página com hard refresh. Confirme `fnControl v1.0.2` no rodapé.

## Testes em 3 passos

1. **Novo envio:** teste um cliente não-Amazon com 1 CRN; depois Amazon com CRN + PO e Amazon com CRN sem PO. Confirme que somente a linha Amazon preenchida exige PO. Adicione 10 linhas, remova linhas intermediárias e confirme renumeração e prévia SH com `26-10-NNR-370010` → `NL2610370010`.
2. **Idioma e valores:** alterne EN/PT/NL, valide textos da tela e erros; confirme `Keep dry!` em envio novo e preservação das instruções na correção. Gere CMR, etiquetas e ambos.
3. **Marca e logos:** sem uploads, confirme ícone fnControl + nome no menu e etiqueta sem logo, com nome/endereço alinhados à esquerda. Envie logos PNG/JPEG/SVG, confirme prévias, menu (38 px), login (64 px), etiqueta e botão Remover logo. Confirme o rodapé `fnControl v1.0.2`.

## Observações técnicas

- O upload aceita PNG, JPEG e SVG até 2 MB. SVGs são recusados se contiverem `<script>`, atributos `on*`, `javascript:` ou `foreignObject`.
- A etiqueta FPDF renderiza PNG/JPEG. Se o logo da etiqueta for SVG, o sistema mantém a identificação textual (nome/endereço) em vez de tentar passar SVG diretamente ao FPDF. Para impressão do logo SVG na etiqueta, converta-o para PNG ou JPEG antes do upload.
- O ZIP contém somente os arquivos novos/alterados. Não contém `config.php`, `storage/`, `install.lock` nem arquivos inalterados.

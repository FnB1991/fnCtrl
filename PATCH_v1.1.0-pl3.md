# fnControl 1.1.0-pl3

**Tipo:** patch incremental  
**Requer:** `1.1.0-pl2`  
**Migração de banco:** `009_cmr_carton_unit.sql` (automática pelo fluxo normal de migrations; sem alteração destrutiva)

## Correções incluídas

### 1. Etiqueta
- Título `QUANTITY - TOTAL SHIPMENT` alterado para `TOTAL QUANTITY`.
- O valor continua usando a mesma regra e formato, por exemplo `13 CARTONS`.
- Os quatro títulos da linha recebem larguras máximas de célula de 33, 37, 37 e 21 mm, evitando invadir a coluna seguinte ou ultrapassar a área da etiqueta.
- O preview HTML da etiqueta usa o mesmo título do PDF.

### 2. CMR: acentuação
- Os recursos Helvetica e Helvetica-Bold do MiniPDF agora declaram `/Encoding /WinAnsiEncoding`.
- O texto UTF-8 continua convertido para Windows-1252 antes de ser gravado no PDF.

### 3. CMR: quantidade de cartons
- `g_v2` contém somente o número, centralizado a 9 pt; a migration também corrige largura, altura e alinhamento do campo existente no banco.
- Novo campo fixo `g_u2`, em x=72.3 mm e y=126.6 mm, mostra `Carton` para quantidade 1 e `Cartons` para 0 ou 2+.
- Atualizados o PDF CMR, o preview ao vivo e `cmr_field_positions_mm.csv`.
- Nova migration `009_cmr_carton_unit.sql` usa `INSERT IGNORE`, adicionando `g_u2` somente quando ainda não existe.
- O importador CSV também reconhece os cabeçalhos existentes `width_mm` e `height_mm`, para importar corretamente as dimensões do campo em instalações novas.

## Validação executada

- Todos os 62 arquivos PHP: lint sem erros; `node --check` do JavaScript também passou.
- `tests/lang_keys_test.php`: EN/PT/NL com paridade de chaves.
- Os 14 scripts de regressão disponíveis (alpha2–alpha6, PL2, PL3, idiomas, visual, segurança e sequência de versão) passaram.
- `tests/pl3_regression_test.php`: 11/11 verificações.
- View `app/views/new.php` executada com PDO simulado; verificados `1` + `Carton` e `13` + `Cartons` no preview.
- CMR gerado pelo `cmr_pdf()` com shipment simulado. Texto extraído confirmou exatamente `Réau`, `Française`, `Köln`, `São Paulo`, `Ålesund`, `13` e `Cartons`.
- Etiqueta gerada pelo `render_labels_pdf()` com FPDF real e dados simulados. Texto extraído confirmou `TOTAL QUANTITY` e `13 CARTONS`; as caixas dos títulos foram verificadas pelas coordenadas do texto no PDF.
- A extensão GD não está instalada neste ambiente de teste. Para executar o gerador FPDF, o teste isolado forneceu um PNG determinístico no lugar da geração do QR. A saída PDF, fontes, textos e posições foram gerados pelo FPDF real; a geração do QR deve ser confirmada no ambiente de produção.
- Instalação simulada sobre uma base PL2 limpa: versão `1.1.0-pl3` e 163/163 checksums do projeto aprovados. O teste de manifest confirmou os 13 arquivos declarados no ZIP e seus SHA-256.
- A migration foi verificada no pacote e por inspeção da instrução idempotente. Não havia servidor MySQL/PDO MySQL disponível para aplicá-la contra um banco real neste ambiente.
- Instalação de produção e impressão física ainda precisam de confirmação após aplicar o patch.

## Critérios de aceite

- [x] Título da etiqueta `TOTAL QUANTITY`.
- [x] Valor da etiqueta permanece `13 CARTONS`.
- [x] Títulos limitados às larguras máximas das respectivas colunas.
- [x] Fontes MiniPDF com WinAnsiEncoding.
- [x] Texto de CMR com os cinco exemplos de acentuação extraído corretamente.
- [x] Quantidade CMR separada da unidade, com `Carton` / `Cartons`.
- [x] Preview CMR e CSV de posições atualizados.
- [x] Migration idempotente adiciona `g_u2` se ausente.
- [x] `lang_keys_test` executado.
- [ ] Aplicação da migration e validação de impressão em produção.
